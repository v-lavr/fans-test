<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Profiles\Actions\RefreshProfile;
use App\Profiles\Contracts\ProfileProviderInterface;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfileConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_competing_fetch_and_reverse_completion(): void
    {
        config(['cache.default' => 'redis', 'database.connections.second' => config('database.connections.mysql')]);
        $p = Profile::create(['scope' => 'fixture', 'username' => 'madison420ivy']);
        $provider = $this->mock(ProfileProviderInterface::class);
        $action = app(RefreshProfile::class);
        $lock = Cache::lock('profile:fetch:'.$p->id, 50);
        $this->assertTrue($lock->get());
        try {
            $action->execute($p->id);
        } finally {
            $lock->release();
        }
        $this->assertNull($p->refresh()->attempt_id);
        $other = DB::connection('second')->table('profiles')->where('id', $p->id);
        $provider->shouldReceive('fetch')->times(3)->andReturnUsing(function () use ($other) {
            $other->update(['attempt_id' => (string) Str::uuid(), 'likes' => 121000, 'refresh_status' => 'succeeded', 'last_success_at' => now()]);

            return (object) ['id' => 5140520, 'username' => 'madison420ivy', 'reactedCount' => 120000];
        }, function () use ($other) {
            $other->update(['attempt_id' => (string) Str::uuid(), 'refresh_status' => 'failed', 'failure_summary' => 'Newer attempt failed']);

            return (object) ['id' => 5140520, 'username' => 'madison420ivy', 'reactedCount' => 123000];
        }, function () use ($other) {
            $other->update(['attempt_id' => (string) Str::uuid(), 'likes' => 124000, 'refresh_status' => 'succeeded', 'failure_summary' => null]);
            throw new \RuntimeException('Late failure', 500);
        });
        $action->execute($p->id);
        $this->assertSame(121000, $p->refresh()->likes);
        $this->assertTrue(Str::isUuid($p->attempt_id));
        $action->execute($p->id);
        $this->assertSame(121000, $p->refresh()->likes);
        $this->assertNull($p->revision);
        $this->assertSame('failed', $p->refresh_status);
        $this->assertSame('Newer attempt failed', $p->failure_summary);
        $this->travel(25)->hours();
        $action->execute($p->id);
        $this->assertSame('succeeded', $p->refresh()->refresh_status);
        $this->assertNull($p->failure_summary);
        $this->assertSame(124000, $p->likes);
        $this->assertSame(1, Profile::count());
    }
}
