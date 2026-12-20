<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\User;
use App\Profiles\Actions\RefreshProfile;
use App\Profiles\Actions\TrackProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProfileScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_intervals_and_shared_dispatch(): void
    {
        $this->freezeSecond();
        config(['queue.default' => 'redis', 'cache.default' => 'redis', 'queue.connections.redis.queue' => 'check-'.uniqid()]);
        $q = Queue::connection('redis');
        try {
            $track = app(TrackProfile::class);
            $users = User::factory()->count(2)->create();
            foreach ($users as $user) {
                $track->execute($user, 'madison420ivy');
            }
            $this->artisan('profiles:schedule')->assertSuccessful();
            $this->assertSame(1, $q->size());
            $p = Profile::sole();
            $this->assertEquals(now(), $p->queued_at);
            $this->assertSame(2, $p->users()->count());
            $this->artisan('queue:work', ['connection' => 'redis', '--once' => true, '--queue' => config('queue.connections.redis.queue')])->assertSuccessful();
            $this->assertSame('succeeded', $p->refresh()->refresh_status);
            $this->assertNull($p->queued_at);
            foreach ([100001 => 24, 100000 => 72, 99999 => 72] as $likes => $hours) {
                $this->assertSame($hours, Profile::intervalHours($likes));
                $p->forceFill(['next_due_at' => now()->addHours($hours)])->save();
                $this->travel($hours * 3600 - 1)->seconds();
                $this->assertFalse($p->isDue());
                $this->assertFalse(Profile::due()->exists());
                $this->travel(1)->seconds();
                $this->assertTrue($p->isDue());
                $this->assertTrue(Profile::due()->exists());
            }
        } finally {
            $q->clear(config('queue.connections.redis.queue'));
        }
    }

    public function test_scheduler_expires_only_overdue_running_attempts(): void
    {
        $this->freezeSecond();
        $p = Profile::create(['scope' => 'fixture', 'username' => 'pending']);
        $p->users()->attach(User::factory()->create());
        $p->forceFill(['refresh_status' => 'running', 'last_attempt_at' => now(), 'attempt_id' => (string) str()->uuid(), 'likes' => 55])->save();
        $this->travel(90)->seconds();
        $this->artisan('profiles:schedule');
        $this->assertSame('running', $p->refresh()->refresh_status);
        $this->travel(1)->seconds();
        $this->artisan('profiles:schedule');
        $this->assertSame('failed', $p->refresh()->refresh_status);
        $this->assertSame(55, $p->likes);
        $p->forceFill(['attempt_id' => (string) str()->uuid(), 'refresh_status' => 'running', 'last_attempt_at' => now()])->save();
        $this->artisan('profiles:schedule');
        $this->assertSame('running', $p->refresh()->refresh_status);
    }

    public function test_lost_delivery_expires_but_future_retry_and_permanent_failure_stay_untouched(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $track = app(TrackProfile::class);
        $track->execute($user, 'madison420ivy');
        $lost = Profile::sole();
        $oldDispatch = $lost->dispatch_id;
        $track->execute($user, 'delayed');
        $delayed = Profile::where('username', 'delayed')->firstOrFail();
        $delayed->forceFill(['retry_at' => now()->addHour()])->save();
        $missing = Profile::create(['scope' => 'fixture', 'username' => 'missing']);
        $missing->users()->attach($user);
        $missing->forceFill(['refresh_status' => 'failed', 'failure_summary' => 'HTTP 404'])->save();

        $this->travel(config('profiles.queue_expiry') + 1)->seconds();
        $this->artisan('profiles:schedule')->assertSuccessful();
        $this->assertSame('failed', $lost->refresh()->refresh_status);
        $this->artisan('profiles:schedule')->assertSuccessful();
        $this->assertSame('queued', $lost->refresh()->refresh_status);
        $this->assertNotSame($oldDispatch, $lost->dispatch_id);
        $this->assertNull(app(RefreshProfile::class)->execute($lost->id, $oldDispatch));
        $this->assertSame(0, $lost->refresh()->fetch_attempts);
        $this->assertSame('queued', $delayed->refresh()->refresh_status);
        $this->assertSame('failed', $missing->refresh()->refresh_status);
        Queue::assertPushed(RefreshProfileJob::class, 3);
    }

    public function test_worker_limits_backlogged_jobs_without_spending_fetch_attempts(): void
    {
        $this->freezeSecond();
        config(['profiles.jobs_per_second' => 1]);
        Queue::fake();
        [$a, $b] = User::factory()->count(2)->create();
        $track = app(TrackProfile::class);
        $track->execute($a, 'a_one');
        $track->execute($a, 'madison420ivy');
        $track->execute($b, 'b_one');
        $this->travel(2)->minutes();
        $action = app(RefreshProfile::class);
        [$first, $second, $other] = Queue::pushed(RefreshProfileJob::class)->all();
        foreach ([$first, $second, $other] as $job) {
            $job->withFakeQueueInteractions()->handle($action);
        }
        $second->assertReleased(1);
        $this->assertSame(0, Profile::findOrFail($second->profileId)->fetch_attempts);
        $this->assertSame(1, Profile::findOrFail($other->profileId)->fetch_attempts);
        $this->travel(1)->seconds();
        $second->withFakeQueueInteractions()->handle($action);
        $this->assertSame('succeeded', Profile::findOrFail($second->profileId)->refresh_status);
    }

    public function test_worker_timeouts_fit_inside_the_execution_lease_and_redis_reservation(): void
    {
        $values = [
            config('profiles.fetch_timeout'), config('profiles.job_timeout'),
            config('horizon.defaults.supervisor-1.timeout'), config('profiles.lock_seconds'),
            config('queue.connections.redis.retry_after'), config('profiles.running_expiry'), config('profiles.queue_expiry'),
        ];
        foreach (array_slice($values, 1) as $index => $value) {
            $this->assertGreaterThan($values[$index], $value);
        }
    }
}
