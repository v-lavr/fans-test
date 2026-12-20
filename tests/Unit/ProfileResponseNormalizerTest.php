<?php

namespace Tests\Unit;

use App\Profiles\ProfileResponseNormalizer;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class ProfileResponseNormalizerTest extends TestCase
{
    private function incident(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/incident.json'), false, 512, JSON_THROW_ON_ERROR);
    }

    public function test_broken_handler_reports_success_and_loses_the_last_valid_count(): void
    {
        $history = [];
        $likes = 120000;
        foreach ($this->incident() as $response) {
            $likes = $response->body->likes ?? 0;
            $history[] = [$response->status, $likes, 'succeeded'];
        }

        $this->assertSame([
            [200, 120000, 'succeeded'],
            [200, 0, 'succeeded'],
            [429, 0, 'succeeded'],
            [500, 0, 'succeeded'],
        ], $history);
    }

    public function test_normalizes_both_incident_formats_and_unversioned_live_data(): void
    {
        $normalizer = new ProfileResponseNormalizer;
        [$old, $new] = $this->incident();
        $this->assertSame(['likes' => 120000, 'revision' => 10], $normalizer->normalize($old->body));
        $this->assertSame(['likes' => 121000, 'revision' => 11], $normalizer->normalize($new->body));
        $this->assertSame(['likes' => 0, 'revision' => null], $normalizer->normalize((object) ['reactedCount' => 0]));
        $this->assertSame(0, $normalizer->normalize((object) ['profile' => (object) ['likes' => 0]])['likes']);
    }

    public function test_invalid_top_level_count_cannot_be_masked_by_a_nested_value(): void
    {
        $this->expectException(UnexpectedValueException::class);
        (new ProfileResponseNormalizer)->normalize((object) ['likes' => null, 'profile' => (object) ['likes' => 1]]);
    }
}
