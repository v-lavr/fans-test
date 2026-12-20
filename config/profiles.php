<?php

use App\Profiles\Providers\FixtureProvider;
use App\Profiles\Providers\PlaywrightProvider;
use App\Profiles\Providers\ScraperProvider;

return [
    'provider' => env('PROFILE_PROVIDER', 'scraper'),
    'sources' => [
        'scraper' => ['class' => ScraperProvider::class, 'scope' => 'live'],
        'playwright' => ['class' => PlaywrightProvider::class, 'scope' => 'live'],
        'fixture' => ['class' => FixtureProvider::class, 'scope' => 'fixture'],
    ],
];
