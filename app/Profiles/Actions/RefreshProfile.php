<?php

namespace App\Profiles\Actions;

use App\Models\Profile;
use App\Profiles\Contracts\ProfileProviderInterface;
use App\Profiles\ProfileResponseNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use UnexpectedValueException;

final class RefreshProfile
{
    public function __construct(private ProfileProviderInterface $provider, private ProfileResponseNormalizer $normalizer) {}

    public function execute(int $id, ?string $dispatchId = null): ?Profile
    {
        $lock = Cache::lock('profile:fetch:'.$id, config('profiles.lock_seconds'));
        if (! $lock->get()) {
            return null;
        }

        try {
            $profile = $this->reserve($id, $dispatchId);
            if (! $profile || $profile->refresh_status !== 'running') {
                return $profile;
            }

            return $this->fetch($profile);
        } catch (QueryException $error) {
            // QueryException messages include SQL bindings, which can contain the entire profile.
            Log::error('Profile database failure', [
                'profile' => $id, 'sqlstate' => $error->getCode(), 'driver_code' => $error->errorInfo[1] ?? null,
                'trace' => array_map(static fn (array $frame): string => ($frame['file'] ?? '').':'.($frame['line'] ?? ''), $error->getTrace()),
            ]);
            throw new RuntimeException('Profile database failure (SQLSTATE '.$error->getCode().')');
        } finally {
            $lock->release();
        }
    }

    private function fetch(Profile $profile): ?Profile
    {
        try {
            $data = $this->provider->fetch($profile->username);
            $normalized = $this->normalizer->normalize($data);

            return $this->accept($profile, $data, $normalized['likes'], $normalized['revision']);
        } catch (ProcessTimedOutException|ConnectionException $error) {
            $reason = $error instanceof ConnectionException ? 'Network error' : 'Fetch timed out';

            return $this->fail($profile, $reason, 10 * $profile->fetch_attempts);
        } catch (UnexpectedValueException $error) {
            return $this->fail($profile, 'Invalid profile');
        } catch (RuntimeException $error) {
            if ($error instanceof QueryException || $error->getCode() < 400 || $error->getCode() > 599) {
                throw $error;
            }

            return $this->httpFailure($profile, $error->getCode());
        }
    }

    private function reserve(int $id, ?string $dispatchId): ?Profile
    {
        return DB::transaction(function () use ($id, $dispatchId) {
            $profile = Profile::lockForUpdate()->find($id);
            if (! $profile || $profile->dispatch_id !== $dispatchId) {
                return null;
            }
            if ($profile->scope !== Profile::activeScope()) {
                if ($dispatchId && $profile->refresh_status === 'queued') {
                    $profile->forceFill(['refresh_status' => 'failed', 'failure_summary' => 'Profile source changed',
                        'dispatch_id' => null, 'queued_at' => null, 'retry_at' => now()])->save();
                }

                return null;
            }
            if (! $profile->isDue()) {
                return null;
            }
            if ($dispatchId && $profile->retry_at?->isFuture()) {
                return $profile;
            }
            $attempt = $dispatchId ? $profile->fetch_attempts + 1 : 1;
            if ($attempt > config('profiles.fetch_attempts')) {
                return null;
            }
            $profile->forceFill([
                'attempt_id' => (string) Str::uuid(), 'fetch_attempts' => $attempt, 'last_attempt_at' => now(),
                'refresh_status' => 'running', 'queued_at' => null, 'retry_at' => null,
            ])->save();

            return $profile;
        });
    }

    private function accept(Profile $profile, object $data, int $likes, ?int $revision): ?Profile
    {
        return DB::transaction(function () use ($profile, $data, $likes, $revision) {
            $current = Profile::lockForUpdate()->findOrFail($profile->id);
            if ($current->attempt_id !== $profile->attempt_id || $current->refresh_status !== 'running'
                || $current->scope !== $profile->scope || $current->username !== $profile->username
                || $current->last_attempt_at->addSeconds(config('profiles.running_expiry'))->lt(now())) {
                return null;
            }

            if (! is_int($data->id ?? null) || $data->id <= 0
                || ! is_string($data->username ?? null) || strtolower($data->username) !== $current->username
                || ($current->external_id !== null && $current->external_id !== $data->id)) {
                return $this->fail($current, 'Profile identity mismatch');
            }
            if ($current->revision !== null && ($revision === null || $revision <= $current->revision)) {
                return $this->fail($current, 'Missing or stale revision');
            }

            $time = now()->toImmutable();
            $current->forceFill([
                'external_id' => $data->id,
                'display_name' => is_string($data->name ?? null) ? $data->name : null,
                'likes' => $likes,
                'raw_payload' => $data,
                'revision' => $revision,
                'refresh_status' => 'succeeded',
                'dispatch_id' => null,
                'failure_summary' => null,
                'last_success_at' => $time,
                'next_due_at' => $time->addHours(Profile::intervalHours($likes)),
            ])->save();

            return $current;
        });
    }

    private function httpFailure(Profile $profile, int $status): ?Profile
    {
        $attempt = $profile->fetch_attempts;
        $delay = match ($status) {
            429 => random_int(10, 25) * $attempt,
            408 => 10 * $attempt,
            500, 502, 503, 504 => 5 * (2 ** ($attempt - 1)),
            default => 0,
        };

        return $this->fail($profile, 'HTTP '.$status, $delay, $status);
    }

    private function fail(Profile $profile, string $reason, int $delay = 0, ?int $status = null): ?Profile
    {
        $retry = $delay && $profile->dispatch_id && $profile->fetch_attempts < config('profiles.fetch_attempts');
        $retryAt = match (true) {
            $retry => now()->addSeconds($delay),
            $status === 403 => now()->addDay(),
            $status >= 400 && $status < 500 && ! $delay => null,
            default => now()->addHour(),
        };
        $changes = [
            'refresh_status' => $retry ? 'queued' : 'failed',
            'queued_at' => $retry ? now() : null,
            'dispatch_id' => $retry ? $profile->dispatch_id : null,
            'retry_at' => $retryAt,
            'failure_summary' => $reason,
        ];
        $updated = Profile::whereKey($profile->id)
            ->where('attempt_id', $profile->attempt_id)
            ->where('refresh_status', 'running')
            ->update($changes);

        return $updated ? $profile->forceFill($changes) : null;
    }
}
