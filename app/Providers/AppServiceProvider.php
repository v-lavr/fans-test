<?php

namespace App\Providers;

use App\Profiles\Contracts\ProfileProviderInterface;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProfileProviderInterface::class, function ($app) {
            $source = config('profiles.sources')[config('profiles.provider')] ?? throw new \InvalidArgumentException('Unknown profile provider.');

            return $app->make($source['class']);
        });
    }
}
