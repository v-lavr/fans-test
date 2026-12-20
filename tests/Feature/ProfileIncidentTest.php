<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Profiles\Actions\RefreshProfile;
use App\Profiles\Actions\TrackProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfileIncidentTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_completion_does_not_prove_a_valid_refresh(): void
    {
        $this->freezeSecond();
        $queue = 'incident-'.uniqid();
        config(['profiles.jobs_per_second' => 10, 'profiles.provider' => 'scraper', 'queue.default' => 'redis', 'queue.connections.redis.queue' => $queue]);
        $redis = Queue::connection('redis');
        $fixtures = json_decode(file_get_contents(base_path('tests/Fixtures/incident.json')), true, 512, JSON_THROW_ON_ERROR);
        [$alice, $bob] = User::factory()->count(2)->create();
        $cases = ['a_old' => 0, 'a_nested' => 1, 'a_limit1' => 2, 'a_limit2' => 2, 'a_server' => 3, 'b_ok' => 1];
        $completed = 0;
        Event::listen(JobProcessed::class, function () use (&$completed) {
            $completed++;
        });
        $started = now()->subDays(4);
        $responses = [];
        $profiles = [];
        try {
            foreach ($cases as $name => $index) {
                $profile = Profile::create(['scope' => 'live', 'username' => $name]);
                $identity = ['id' => $profile->id, 'username' => $name];
                $profile->forceFill([
                    'external_id' => $profile->id, 'likes' => 120000, 'revision' => $index === 0 ? 9 : 10,
                    'last_success_at' => $started, 'next_due_at' => $started->copy()->addDay(),
                    'raw_payload' => $identity + ['likes' => 120000, 'revision' => $index === 0 ? 9 : 10],
                ])->save();
                $profiles[$name] = $profile;
                $response = $fixtures[$index];
                $responses['*fetch-profile.cjs*'.$name.'*'] = $response['status'] === 200
                    ? Process::result(json_encode($identity + $response['body']))
                    : Process::result(errorOutput: (string) $response['status'], exitCode: 1);
                $user = $name === 'b_ok' ? $bob : $alice;
                $this->assertSame('Queued', app(TrackProfile::class)->execute($user, $name));
            }
            Process::preventStrayProcesses();
            Process::fake($responses);
            $this->assertSame(count($cases), $redis->size($queue));
            $observed = [];
            $report = '';
            $valid = 0;
            $maxAge = 0;
            foreach ($cases as $name => $index) {
                $oldest = Profile::where('refresh_status', 'queued')->oldest('queued_at')->firstOrFail();
                $maxAge = max($maxAge, now()->timestamp - $oldest->queued_at->timestamp);
                $this->artisan('queue:work', ['connection' => 'redis', '--once' => true, '--queue' => $queue])->assertSuccessful();
                $row = $profiles[$name]->refresh();
                $advanced = $row->last_success_at->gt($started);
                $observed[$name] = [$row->refresh_status, $row->likes, $row->revision, $advanced];
                if ($index < 2 && $advanced && $row->likes === ($index === 0 ? 120000 : 121000) && $row->revision === $fixtures[$index]['body']['revision']) {
                    $valid++;
                }
                $report .= sprintf("%s HTTP %d status=%s likes=%d revision=%s success_advanced=%d\n", $name, $fixtures[$index]['status'], $row->refresh_status, $row->likes, $row->revision ?? 'null', $advanced);
                $this->travel(1)->seconds();
            }
            Process::assertRanTimes(fn ($process): bool => in_array(resource_path('js/fetch-profile.cjs'), $process->command, true), count($cases));
            $report .= sprintf("processed=%d valid=%d attempts_per_valid=%.1f max_pending_age=%ds (simulated)\n", $completed, $valid, $completed / max(1, $valid), $maxAge);
            if (getenv('INCIDENT_REPORT') === '1') {
                fwrite(STDERR, $report);
            }
            $this->assertSame(6, $completed);
            $this->assertSame([
                'a_old' => ['succeeded', 120000, 10, true],
                'a_nested' => ['succeeded', 121000, 11, true],
                'a_limit1' => ['queued', 120000, 10, false],
                'a_limit2' => ['queued', 120000, 10, false],
                'a_server' => ['queued', 120000, 10, false],
                'b_ok' => ['succeeded', 121000, 11, true],
            ], $observed);
            foreach ([2, 3] as $attempt) {
                $this->assertSame(3, $redis->delayedSize($queue));
                $this->assertSame(3 * $attempt, $completed);
                $this->travel(61)->seconds();
                $this->artisan('profiles:schedule')->assertSuccessful();
                $this->assertSame(3, $redis->size($queue));
                $this->artisan('queue:work', ['connection' => 'redis', '--queue' => $queue, '--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();
            }
            $this->assertSame(12, $completed);
            $this->assertSame(3, Profile::where('refresh_status', 'failed')->where('likes', 120000)->count());
            $this->travel(2)->minutes();
            $this->artisan('profiles:schedule')->assertSuccessful();
            $this->assertSame(0, $redis->size($queue));
            $this->travel(1)->hour();
            $this->artisan('profiles:schedule')->assertSuccessful();
            $this->assertSame(3, $redis->size($queue));
            $this->assertSame(3, Profile::where('refresh_status', 'queued')->count());
        } finally {
            $redis->clear($queue);
        }
    }

    public function test_retry_delays_and_permanent_failures(): void
    {
        config(['profiles.provider' => 'scraper']);
        $profile = Profile::create(['scope' => 'live', 'username' => 'policy']);
        $this->freezeSecond();
        $responses = Process::sequence();
        foreach ([429, 429, 500, 503, 408, 408, 404, 403, 429, 'NETWORK_ERROR'] as $status) {
            $responses->push(Process::result(errorOutput: (string) $status, exitCode: 1));
        }
        $responses->push(json_encode(['id' => 42, 'username' => 'policy', 'reactedCount' => 120000]));
        Process::fake(['*' => $responses]);
        $action = app(RefreshProfile::class);
        $dispatch = (string) Str::uuid();
        foreach ([[1, 10, 25], [2, 20, 50], [1, 5, 5], [2, 10, 10], [1, 10, 10], [2, 20, 20],
            [1, null, null], [1, 86400, 86400], [3, 3600, 3600], [1, 10, 10]] as [$attempt, $min, $max]) {
            $profile->forceFill(['dispatch_id' => $dispatch, 'fetch_attempts' => $attempt - 1, 'refresh_status' => 'queued'])->save();
            $action->execute($profile->id, $dispatch);
            $profile->refresh();
            $this->assertSame($min && $min < 3600 ? 'queued' : 'failed', $profile->refresh_status);
            $this->assertNull($profile->last_success_at);
            if ($min === null) {
                $this->assertNull($profile->retry_at);
            } else {
                $this->assertTrue($profile->retry_at->betweenIncluded(now()->addSeconds($min), now()->addSeconds($max)));
                $this->travel($max)->seconds();
            }
        }
        $action->execute($profile->id, $dispatch);
        $this->assertSame('succeeded', $profile->refresh()->refresh_status);
        $this->assertSame(120000, $profile->likes);
        $this->assertTrue($responses->isEmpty());
    }
}
