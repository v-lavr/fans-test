<?php

namespace App\Profiles\Providers;

use App\Profiles\Contracts\ProfileProviderInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use UnexpectedValueException;

final class ScraperProvider implements ProfileProviderInterface
{
    public function fetch(string $username): object
    {
        $maxBytes = config('profiles.max_response_bytes');
        if (! is_int($maxBytes) || $maxBytes < 1) {
            throw new RuntimeException('Invalid profile response size limit');
        }

        $result = Process::timeout(config('profiles.fetch_timeout'))->run([
            'node', resource_path('js/fetch-profile.cjs'), $username, (string) $maxBytes,
        ]);

        if ($result->failed()) {
            $status = trim($result->errorOutput());
            if ($status === 'NETWORK_ERROR') {
                throw new ConnectionException('Network error');
            }
            if (preg_match('/^[45][0-9]{2}$/', $status)) {
                throw new RuntimeException('HTTP '.$status, (int) $status);
            }

            throw new UnexpectedValueException('Scraper unavailable');
        }

        $payload = $result->output();
        if (strlen($payload) > $maxBytes) {
            throw new UnexpectedValueException('Response too large');
        }

        $profile = json_decode($payload);
        if (! is_object($profile)) {
            throw new UnexpectedValueException('Invalid response');
        }

        return $profile;
    }
}
