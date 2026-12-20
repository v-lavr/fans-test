<?php

namespace Tests\Incident;

use App\Models\Profile;
use App\Models\User;
use App\Profiles\Actions\RefreshProfile;
use App\Profiles\Actions\TrackProfile;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class BrokenQueueIncidentTest extends TestCase
{
    use DatabaseMigrations;

    private string $queue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->queue = 'broken-'.uniqid();
        config([
            'profiles.provider' => 'scraper', 'queue.default' => 'redis',
            'queue.connections.redis.queue' => $this->queue,
            'queue.connections.redis.retry_after' => 60,
        ]);
        Process::preventStrayProcesses();
    }

    protected function tearDown(): void
    {
        if (isset($this->queue)) {
            Queue::connection('redis')->clear($this->queue);
        }
        parent::tearDown();
    }

    private function work(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'redis', '--queue' => $this->queue,
            '--stop-when-empty' => true, '--sleep' => 0, '--max-time' => 15,
        ])->assertSuccessful();
    }

    public function test_burst_starves_second_account_and_masks_the_outage(): void
    {
        $redis = Queue::connection('redis');
        [$alice, $bob] = User::factory()->count(2)->create();
        $fixtures = json_decode(file_get_contents(base_path('tests/Fixtures/incident.json')), true, 512, JSON_THROW_ON_ERROR);
        $cases = array_fill_keys(array_map(fn (int $i): string => "a_limit_$i", range(1, 10)), 2);
        $cases += ['a_server' => 3, 'a_nested' => 1, 'b_one' => 0, 'b_two' => 0, 'b_three' => 0];
        $sent = [];
        foreach ($cases as $name => $index) {
            $profile = Profile::create(['scope' => 'live', 'username' => $name]);
            $revision = $index === 0 ? 9 : 10;
            $profile->forceFill([
                'external_id' => $profile->id, 'likes' => 120000, 'revision' => $revision,
                'raw_payload' => ['likes' => 120000, 'revision' => $revision],
                'last_success_at' => now()->subDays(4), 'next_due_at' => now()->subDay(),
            ])->save();
            $sent[$name] = hrtime(true);
            $account = str_starts_with($name, 'a_') ? $alice : $bob;
            $this->assertSame('Queued', app(TrackProfile::class)->execute($account, $name));
        }
        $this->assertSame(count($cases), $redis->pendingSize($this->queue));
        $attempts = $completed = $valid = $peak = 0;
        $trace = [];
        $limited = true;
        Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$trace) {
            $trace = ['job' => $event->job->uuid(), 'delivery' => $event->job->attempts(), 'start' => hrtime(true)];
        });
        Process::fake(function (PendingProcess $process) use (&$attempts, &$trace, &$limited, $cases, $fixtures): FakeProcessResult {
            $name = $process->command[2];
            $profile = Profile::where('username', $name)->firstOrFail();
            $response = $fixtures[$limited ? $cases[$name] : 1];
            $trace += ['name' => $name, 'http' => $response['status'], 'attempt' => $profile->attempt_id];
            $attempts++;
            if ($response['status'] === 429) {
                usleep(250000);
            }

            return $response['status'] === 200
                ? Process::result(json_encode(['id' => $profile->id, 'username' => $name] + $response['body']))
                : Process::result(errorOutput: (string) $response['status'], exitCode: 1);
        });
        $waits = [];
        Event::listen(JobProcessed::class, function () use (&$trace, &$waits, &$completed, &$valid, &$peak, $sent, $redis) {
            $name = $trace['name'];
            $row = Profile::where('username', $name)->firstOrFail();
            $waits[$name] = round(($trace['start'] - $sent[$name]) / 1e6, 1);
            $oldest = $redis->creationTimeOfOldestPendingJob($this->queue);
            $age = $oldest === null ? 0 : now()->timestamp - $oldest;
            $peak = max($peak, $age);
            $completed++;
            if ($trace['http'] === 200 && $row->likes === 120000 && $row->revision === 10 && $row->refresh_status === 'succeeded') {
                $valid++;
            }
            fprintf(STDERR, "account=%s profile=%s job=%s delivery=%d attempt=%s http=%d wait_ms=%.1f pending_age_s=%d status=%s likes=%d revision=%s\n",
                strtoupper($name[0]), $name, $trace['job'], $trace['delivery'], $trace['attempt'], $trace['http'],
                $waits[$name], $age, $row->refresh_status, $row->likes, $row->revision ?? 'null');
        });

        $this->work();
        $zeros = Profile::where('likes', 0)->where('refresh_status', 'succeeded')->count();
        fprintf(STDERR, "burst processed=%d attempts=%d valid=%d attempts_per_valid=%.2f false_successes=%d peak_pending_age_s=%d first_B_wait_ms=%.1f\n",
            $completed, $attempts, $valid, $attempts / max(1, $valid), $zeros, $peak, $waits['b_one']);
        $this->assertSame(array_keys($cases), array_keys($waits));
        $this->assertSame([15, 15, 3, 12], [$completed, $attempts, $valid, $zeros]);
        $this->assertGreaterThanOrEqual(2500, $waits['b_one']);
        $this->assertGreaterThanOrEqual(2, $peak);
        $this->assertSame(12, Profile::where('likes', 0)->where('last_success_at', '>', now()->subMinute())->where('next_due_at', '>', now()->addHours(71))->count());

        $limited = false;
        $this->travel(61)->seconds();
        $this->artisan('profiles:schedule')->assertSuccessful();
        fprintf(STDERR, "limits_cleared simulated_advance_s=61 queued=%d still_zero=%d\n", $redis->size($this->queue), Profile::where('likes', 0)->count());
        $this->assertSame(0, $redis->size($this->queue));
    }

    public function test_late_old_format_response_overwrites_newer_revision(): void
    {
        config(['cache.default' => 'array']);
        $profile = Profile::create(['scope' => 'live', 'username' => 'a_overlap']);
        $profile->forceFill(['likes' => 120000, 'revision' => 9])->save();
        [$old, $new] = json_decode(file_get_contents(base_path('tests/Fixtures/incident.json')), true, 512, JSON_THROW_ON_ERROR);
        $identity = ['id' => $profile->id, 'username' => $profile->username];
        $first = true;
        Process::fake(function () use (&$first, $profile, $identity, $old, $new): FakeProcessResult {
            if (! $first) {
                return Process::result(json_encode($identity + $new['body']));
            }
            $first = false;
            $this->travel(51)->seconds();
            app(RefreshProfile::class)->execute($profile->id);
            $profile->refresh();
            $this->assertSame(11, $profile->revision);
            $this->assertSame(0, $profile->likes);
            fprintf(STDERR, "overlap first_completion revision=%d likes=%d expected_likes=121000\n", $profile->revision, $profile->likes);

            return Process::result(json_encode($identity + $old['body']));
        });
        app(RefreshProfile::class)->execute($profile->id);
        $profile->refresh();
        $this->assertSame(10, $profile->revision);
        $this->assertSame(120000, $profile->raw_payload->likes);
        $this->assertSame(0, $profile->likes);
        fprintf(STDERR, "overlap late_completion revision=%d likes=%d payload_likes=%d status=%s\n", $profile->revision, $profile->likes, $profile->raw_payload->likes, $profile->refresh_status);
    }

    public function test_redelivery_after_commit_before_ack(): void
    {
        $redis = Queue::connection('redis');
        Process::fake(['*' => Process::result('{"id":42,"username":"b_replay","likes":120000,"revision":10}')]);
        $this->assertSame('Queued', app(TrackProfile::class)->execute(User::factory()->create(), 'b_replay'));
        $job = $redis->pop($this->queue);
        $this->assertSame(1, $job->attempts());
        Profile::updated(function (Profile $row) {
            if ($row->refresh_status === 'succeeded') {
                throw new RuntimeException('Injected interruption after save');
            }
        });
        try {
            $job->fire();
            $this->fail('Missing interruption');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected interruption after save', $exception->getMessage());
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, $redis->reservedSize($this->queue));
        $before = Profile::sole()->getAttributes();
        $this->assertSame(120000, $before['likes']);
        $failed = null;
        Event::listen(JobFailed::class, function (JobFailed $event) use (&$failed) {
            $failed = $event;
        });
        $this->travel(61)->seconds();
        $this->work();
        $this->assertNotNull($failed);
        $this->assertSame($job->uuid(), $failed->job->uuid());
        $this->assertSame(2, $failed->job->attempts());
        $this->assertInstanceOf(MaxAttemptsExceededException::class, $failed->exception);
        $this->assertSame($before, Profile::sole()->getAttributes());
        $this->assertSame(0, $redis->size($this->queue));
        Process::assertRanTimes(fn (): bool => true, 1);
        fprintf(STDERR, "replay job=%s deliveries=2 fetches=1 retry_after_s=60 simulated_advance_s=61 result=MaxAttemptsExceededException snapshot_unchanged=true\n", $job->uuid());
    }
}
