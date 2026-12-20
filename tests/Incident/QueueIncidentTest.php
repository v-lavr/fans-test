<?php

namespace Tests\Incident;

use App\Models\Profile;
use App\Models\User;
use App\Profiles\Actions\RefreshProfile;
use App\Profiles\Actions\TrackProfile;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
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
use Tests\TestCase;

class QueueIncidentTest extends TestCase
{
    use DatabaseMigrations;

    private string $queue;

    private bool $broken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->broken = getenv('INCIDENT_MODE') === 'broken';
        $this->queue = 'incident-'.uniqid();
        config([
            'cache.default' => 'redis', 'cache.stores.redis.prefix' => $this->queue.':',
            'profiles.jobs_per_second' => 3, 'profiles.provider' => 'scraper', 'queue.default' => 'redis',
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

    private function work(int $jobs = 1, bool $simulated = false): void
    {
        $this->artisan('queue:work', [
            'connection' => 'redis', '--queue' => $this->queue,
            '--max-jobs' => $jobs, '--stop-when-empty' => $simulated, '--sleep' => $simulated ? 0 : 1, '--max-time' => 15,
        ])->assertSuccessful();
    }

    public function test_two_account_burst_and_recovery(): void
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
        $this->assertSame(count($cases), $redis->size($this->queue));
        $attempts = $completed = $valid = $peak = $throttled = 0;
        $trace = [];
        $limited = true;
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$trace) {
            if ($event->message === 'Profile delivery') {
                $trace['retry'] = $event->context['retry_seconds'];
            }
        });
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
        Event::listen(JobProcessed::class, function () use (&$trace, &$waits, &$completed, &$valid, &$peak, $sent, $redis, &$limited, $cases, &$throttled) {
            if (! isset($trace['name'])) {
                $throttled++;

                return;
            }
            $name = $trace['name'];
            $row = Profile::where('username', $name)->firstOrFail();
            $waits[$name] ??= round(($trace['start'] - $sent[$name]) / 1e6, 1);
            $oldest = $redis->creationTimeOfOldestPendingJob($this->queue);
            $age = $oldest === null ? 0 : now()->timestamp - $oldest;
            if ($limited) {
                $peak = max($peak, $age);
            }
            $completed++;
            $expected = $cases[$name] === 0 ? [120000, 10] : [121000, 11];
            if ($trace['http'] === 200 && [$row->likes, $row->revision] === $expected && $row->refresh_status === 'succeeded') {
                $valid++;
            }
            fprintf(STDERR, "account=%s profile=%s job=%s delivery=%d attempt=%s http=%d retry_s=%s first_wait_ms=%.1f first_wave_pending_age_s=%s status=%s likes=%d revision=%s\n",
                strtoupper($name[0]), $name, $trace['job'], $trace['delivery'], $trace['attempt'], $trace['http'], $trace['retry'] ?? '-',
                $waits[$name], $limited ? $age : '-', $row->refresh_status, $row->likes, $row->revision ?? 'null');
        });

        $drain = function (int $target) use (&$attempts, &$limited): void {
            $deadline = time() + 20;
            while ($attempts < $target && time() < $deadline) {
                if (! $limited) {
                    $this->travel(1)->seconds();
                }
                $this->work($target - $attempts, ! $limited);
            }
            $this->assertSame($target, $attempts);
        };
        $drain(count($cases));
        $zeros = Profile::where('likes', 0)->where('refresh_status', 'succeeded')->count();
        fprintf(STDERR, "burst processed=%d attempts=%d valid=%d attempts_per_valid=%.2f false_successes=%d peak_pending_age_s=%d first_B_wait_ms=%.1f\n",
            $completed, $attempts, $valid, $attempts / max(1, $valid), $zeros, $peak, $waits['b_one']);
        $this->assertSame(15, count($waits));
        if ($this->broken) {
            $this->assertSame(array_keys($cases), array_keys($waits));
            $this->assertSame([15, 15, 3, 12], [$completed, $attempts, $valid, $zeros]);
            $this->assertGreaterThanOrEqual(2500, $waits['b_one']);
            $this->assertGreaterThanOrEqual(2, $peak);
            $this->assertSame(12, Profile::where('likes', 0)->where('last_success_at', '>', now()->subMinute())->where('next_due_at', '>', now()->addHours(71))->count());
        } else {
            $this->assertSame([15, 15, 4, 0], [$completed, $attempts, $valid, $zeros]);
            $this->assertLessThan($waits['a_limit_10'], $waits['b_three']);
            $this->assertSame(3, Profile::where('username', 'like', 'b%')->where('refresh_status', 'succeeded')->count());
            $this->assertSame(11, $redis->delayedSize($this->queue));
            $this->assertSame(11, Profile::where('refresh_status', 'queued')->where('likes', 120000)
                ->where('revision', 10)->where('last_success_at', '<', now()->subDays(3))->count());
        }

        $limited = false;
        $this->travel(61)->seconds();
        $this->artisan('profiles:schedule')->assertSuccessful();
        fprintf(STDERR, "limits_cleared simulated_advance_s=61 queued=%d still_zero=%d\n", $redis->size($this->queue), Profile::where('likes', 0)->count());
        if (! $this->broken) {
            $this->assertSame(11, $redis->size($this->queue));
            $drain(26);
            $this->assertSame(26, $attempts);
            $this->assertSame(15, $valid);
            foreach (Profile::all() as $row) {
                $this->assertSame('succeeded', $row->refresh_status);
                $this->assertNull($row->failure_summary);
                $this->assertSame($row->revision, $row->raw_payload->revision);
                $this->assertSame($row->likes, $row->raw_payload->likes ?? $row->raw_payload->profile->likes);
            }
        }
        $this->assertSame(0, $redis->size($this->queue));
        fprintf(STDERR, "final deliveries=%d throttled=%d attempts=%d valid=%d attempts_per_valid=%.2f wrong_zeros=%d queue_remaining=0\n",
            $completed + $throttled, $throttled, $attempts, $valid, $attempts / $valid, Profile::where('likes', 0)->count());
    }

    public function test_late_old_format_response(): void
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
            $this->assertSame($this->broken ? 0 : 121000, $profile->likes);
            fprintf(STDERR, "overlap first_completion revision=%d likes=%d expected_likes=121000\n", $profile->revision, $profile->likes);

            return Process::result(json_encode($identity + $old['body']));
        });
        app(RefreshProfile::class)->execute($profile->id);
        $profile->refresh();
        $this->assertSame($this->broken ? 10 : 11, $profile->revision);
        $payloadLikes = $profile->raw_payload->likes ?? $profile->raw_payload->profile->likes;
        $this->assertSame($this->broken ? 120000 : 121000, $payloadLikes);
        $this->assertSame($this->broken ? 0 : 121000, $profile->likes);
        fprintf(STDERR, "overlap late_completion revision=%d likes=%d payload_likes=%d status=%s\n", $profile->revision, $profile->likes, $payloadLikes, $profile->refresh_status);
    }

    public function test_redelivery_after_commit_before_ack(): void
    {
        $redis = Queue::connection('redis');
        Process::fake(['*' => Process::result('{"id":42,"username":"b_replay","likes":120000,"revision":10}')]);
        $this->assertSame('Queued', app(TrackProfile::class)->execute(User::factory()->create(), 'b_replay'));
        $job = $redis->pop($this->queue);
        $this->assertSame(1, $job->attempts());
        // Invoke the action while the actual Redis delivery remains reserved, withholding ACK.
        $profile = Profile::sole();
        app(RefreshProfile::class)->execute($profile->id, $profile->dispatch_id);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, $redis->reservedSize($this->queue));
        $before = Profile::sole()->getAttributes();
        $this->assertSame(120000, $before['likes']);
        $failed = null;
        Event::listen(JobFailed::class, function (JobFailed $event) use (&$failed) {
            $failed = $event;
        });
        $replayed = null;
        Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$replayed) {
            $replayed = $event->job;
        });
        $this->travel(61)->seconds();
        $this->work();
        $this->assertSame($job->uuid(), $replayed->uuid());
        $this->assertSame(2, $replayed->attempts());
        if ($this->broken) {
            $this->assertInstanceOf(MaxAttemptsExceededException::class, $failed->exception);
        } else {
            $this->assertNull($failed);
            $this->assertTrue($replayed->isDeleted());
        }
        $this->assertSame($before, Profile::sole()->getAttributes());
        $this->assertSame(0, $redis->size($this->queue));
        Process::assertRanTimes(fn (): bool => true, 1);
        fprintf(STDERR, "replay job=%s deliveries=2 fetches=1 retry_after_s=60 simulated_advance_s=61 result=%s snapshot_unchanged=true\n", $job->uuid(), $failed ? 'MaxAttemptsExceededException' : 'acknowledged');
    }
}
