<?php

use App\Profiles\Providers\FixtureProvider;
use App\Profiles\Providers\PlaywrightProvider;
use App\Profiles\Providers\ScraperProvider;

return [
    'fetch_timeout' => 25,
    'job_timeout' => 35,
    'lock_seconds' => 50,
    'running_expiry' => 90,
    'queue_expiry' => 900,
    'fetch_attempts' => 3,
    'max_response_bytes' => (int) env('PROFILE_MAX_RESPONSE_KIB', 1024) * 1024,
    'jobs_per_second' => env('PROFILE_JOBS_PER_SECOND', 3),
    'provider' => env('PROFILE_PROVIDER', 'scraper'),
    'sources' => [
        'scraper' => ['class' => ScraperProvider::class, 'scope' => 'live'],
        'playwright' => ['class' => PlaywrightProvider::class, 'scope' => 'live'],
        'fixture' => ['class' => FixtureProvider::class, 'scope' => 'fixture'],
    ],
];
