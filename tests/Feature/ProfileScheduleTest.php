<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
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
}
