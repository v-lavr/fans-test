<?php

namespace App\Profiles\Providers;

use App\Profiles\Contracts\ProfileProviderInterface;

final class PlaywrightProvider implements ProfileProviderInterface
{
    public function fetch(string $username): object
    {
        throw new \LogicException('Playwright unavailable');
    }
}
