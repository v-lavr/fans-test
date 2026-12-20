<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Profiles\Actions\RefreshProfile;
use App\Profiles\Contracts\ProfileProviderInterface;
use App\Profiles\Providers\ScraperProvider;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

class ProfileValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_and_failed_responses_preserve_the_snapshot(): void
    {
        config(['profiles.provider' => 'scraper']);
        $p = Profile::create(['scope' => 'live', 'username' => 'madison420ivy']);
        $base = ['id' => 5140520, 'username' => 'madison420ivy', 'favoritedCount' => 42, 'extra' => ['nested' => null]];
        $seq = Process::sequence([
            json_encode($base + ['reactedCount' => 0]),
            Process::result(errorOutput: '429', exitCode: 1),
            Process::result(errorOutput: '500', exitCode: 1),
            'broken',
            json_encode($base),
        ]);
        Process::fake(['*' => $seq]);
        foreach ([-1, 'abc', null, false] as $v) {
            $seq->push(json_encode($base + ['reactedCount' => $v]));
        }
        $seq->push(json_encode($base + ['error' => 'Unavailable', 'reactedCount' => 1]));
        $seq->push(json_encode(['id' => 999, 'username' => 'madison420ivy', 'reactedCount' => 10]));
        $seq->push(json_encode(['id' => 5140520, 'username' => 'other', 'reactedCount' => 10]));
        $seq->push(json_encode(['username' => 'madison420ivy', 'reactedCount' => 10]));
        $action = app(RefreshProfile::class);
        $action->execute($p->id);
        $p->refresh();
        $this->assertSame(0, $p->likes);
        $this->assertTrue(property_exists($p->raw_payload->extra, 'nested'));
        $before = $p->only('external_id', 'likes', 'revision', 'raw_payload', 'last_success_at', 'next_due_at');
        $this->travel(73)->hours();
        for ($i = 0; $i < 12; $i++) {
            $action->execute($p->id);
            $p->refresh();
            $this->assertSame('failed', $p->refresh_status);
            $this->assertEquals($before, $p->only(array_keys($before)));
        }
        $this->assertTrue($seq->isEmpty());
    }

    public function test_only_a_strictly_newer_revision_can_replace_a_versioned_snapshot(): void
    {
        config(['profiles.provider' => 'scraper']);
        $profile = Profile::create(['scope' => 'live', 'username' => 'madison420ivy']);
        $identity = ['id' => 5140520, 'username' => 'madison420ivy'];
        $responses = Process::sequence();
        foreach ([
            ['likes' => 120000, 'revision' => 10],
            ['profile' => ['likes' => 121000], 'revision' => 11],
            ['likes' => 120000, 'revision' => 10],
            ['likes' => 0, 'revision' => 11],
            ['reactedCount' => 0],
            ['likes' => 122000, 'revision' => 12],
        ] as $body) {
            $responses->push(json_encode($identity + $body));
        }
        Process::fake(['*' => $responses]);
        $action = app(RefreshProfile::class);
        $action->execute($profile->id);
        $this->assertSame(10, $profile->refresh()->revision);
        $this->travel(25)->hours();
        $action->execute($profile->id);
        $this->assertSame(11, $profile->refresh()->revision);
        $this->assertSame(121000, $profile->likes);
        $snapshot = $profile->only('external_id', 'likes', 'revision', 'raw_payload', 'last_success_at', 'next_due_at');
        $this->travel(25)->hours();
        for ($i = 0; $i < 3; $i++) {
            $previous = $profile->attempt_id;
            $action->execute($profile->id);
            $profile->refresh();
            $this->assertNotSame($previous, $profile->attempt_id);
            $this->assertSame('failed', $profile->refresh_status);
            $this->assertEquals($snapshot, $profile->only(array_keys($snapshot)));
        }
        $action->execute($profile->id);
        $this->assertSame(12, $profile->refresh()->revision);
        $this->assertSame('succeeded', $profile->refresh_status);
        $this->assertNull($profile->failure_summary);
        $this->assertTrue($responses->isEmpty());
    }

    public function test_scraper_enforces_the_configured_byte_limit(): void
    {
        $payload = '{"id":1}';
        $limit = strlen(Process::result($payload)->output());
        config(['profiles.max_response_bytes' => $limit]);
        Process::fake(['*' => Process::sequence([$payload, '{"id":12}'])]);
        $provider = app(ScraperProvider::class);
        $this->assertSame(1, $provider->fetch('sample')->id);
        Process::assertRan(['node', resource_path('js/fetch-profile.cjs'), 'sample', (string) $limit]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Response too large');
        $provider->fetch('sample');
    }

    public function test_unexpected_error_is_propagated_and_the_execution_lock_is_released(): void
    {
        $profile = Profile::create(['scope' => 'fixture', 'username' => 'error']);
        $provider = $this->mock(ProfileProviderInterface::class);
        $provider->shouldReceive('fetch')->once()->andThrow(new \TypeError('Unexpected type'));
        try {
            app(RefreshProfile::class)->execute($profile->id);
            $this->fail('Expected the original error');
        } catch (\TypeError $error) {
            $this->assertSame('Unexpected type', $error->getMessage());
        }
        $this->assertTrue(Cache::lock('profile:fetch:'.$profile->id, 1)->get(fn (): bool => true));
    }

    public function test_query_diagnostics_do_not_include_bindings(): void
    {
        $profile = Profile::create(['scope' => 'fixture', 'username' => 'error']);
        $provider = $this->mock(ProfileProviderInterface::class);
        $provider->shouldReceive('fetch')->once()->andThrow(new QueryException(
            'mysql', 'select ?', ['private-data'], new RuntimeException('private-data', 23000)
        ));
        Log::spy();
        try {
            app(RefreshProfile::class)->execute($profile->id);
            $this->fail('Expected a database failure');
        } catch (RuntimeException $error) {
            $this->assertSame('Profile database failure (SQLSTATE 23000)', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context): bool => $context['sqlstate'] === 23000 && ! empty($context['trace']) && ! str_contains(json_encode($context), 'private-data'));
    }
}
