<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Profiles\Actions\TrackProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProfileIncidentTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_completion_does_not_prove_a_valid_refresh(): void
    {
        $this->freezeSecond();
        $queue = 'incident-'.uniqid();
        config(['profiles.provider' => 'scraper', 'queue.default' => 'redis', 'queue.connections.redis.queue' => $queue]);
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
            $this->assertSame(0, $redis->size($queue));
            $this->assertSame([
                'a_old' => ['succeeded', 120000, 10, true],
                'a_nested' => ['succeeded', 121000, 11, true],
                'a_limit1' => ['failed', 120000, 10, false],
                'a_limit2' => ['failed', 120000, 10, false],
                'a_server' => ['failed', 120000, 10, false],
                'b_ok' => ['succeeded', 121000, 11, true],
            ], $observed);
        } finally {
            $redis->clear($queue);
        }
    }
}
