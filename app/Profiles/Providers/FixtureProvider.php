<?php

namespace App\Profiles\Providers;

use App\Profiles\Contracts\ProfileProviderInterface;

final class FixtureProvider implements ProfileProviderInterface
{
    public function fetch(string $username): object
    {
        $profile = json_decode(file_get_contents(base_path('tests/Fixtures/profile.json')), false, 512, JSON_THROW_ON_ERROR);

        if ($username !== strtolower($profile->username)) {
            throw new \RuntimeException('Fixture unavailable', 404);
        }

        return $profile;
    }
}
