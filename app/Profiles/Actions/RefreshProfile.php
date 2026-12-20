<?php

namespace App\Profiles\Actions;

use App\Models\Profile;
use App\Profiles\Contracts\ProfileProviderInterface;
use App\Profiles\ProfileResponseNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;

final class RefreshProfile
{
    public const EXPIRY_SECONDS = 90;

    public function __construct(private ProfileProviderInterface $provider, private ProfileResponseNormalizer $normalizer) {}

    /** Returns the retry delay, zero on terminal failure, or null on success or a skipped delivery. */
    public function execute(int $id, int $attempt = 1, int $limit = 1): ?int
    {
        $delay = null;
        Cache::lock('profile:fetch:'.$id, 50)->get(function () use ($id, $attempt, $limit, &$delay) {
            $profile = $this->reserve($id);
            if (! $profile) {
                return;
            }
            try {
                $data = $this->provider->fetch($profile->username);
                $normalized = $this->normalizer->normalize($data);
                $this->accept($profile, $data, $normalized['likes'], $normalized['revision']);
            } catch (Throwable $error) {
                $retry = $attempt < $limit ? $this->retryDelay($error, $attempt) : 0;
                if ($this->fail($profile, $error, $retry)) {
                    $delay = $retry;
                }
                if ($error instanceof QueryException || $error instanceof \Error) {
                    throw new \RuntimeException('Profile processing failed.');
                }
            }
        });

        return $delay;
    }

    private function retryDelay(Throwable $error, int $attempt): int
    {
        $status = $error->getCode();

        return match (true) {
            $status === 429 => random_int(10, 25) * $attempt,
            $error instanceof ProcessTimedOutException, $status === 408 => 10 * $attempt,
            in_array($status, [500, 502, 503, 504], true) => 5 * (2 ** ($attempt - 1)),
            default => 0,
        };
    }

    private function reserve(int $id): ?Profile
    {
        return DB::transaction(function () use ($id) {
            $profile = Profile::due()->lockForUpdate()->find($id);
            if (! $profile) {
                return null;
            }
            $profile->forceFill(['attempt_id' => (string) Str::uuid(), 'last_attempt_at' => now(), 'refresh_status' => 'running', 'queued_at' => null])->save();

            return $profile;
        });
    }

    private function accept(Profile $profile, object $data, int $likes, ?int $revision): void
    {
        DB::transaction(function () use ($profile, $data, $likes, $revision) {
            $current = Profile::lockForUpdate()->findOrFail($profile->id);
            if ($current->attempt_id !== $profile->attempt_id || $current->refresh_status !== 'running'
                || $current->scope !== $profile->scope || $current->username !== $profile->username
                || $current->last_attempt_at->addSeconds(self::EXPIRY_SECONDS)->lt(now())) {
                return;
            }

            if ($current->revision !== null && ($revision === null || $revision <= $current->revision)) {
                throw new UnexpectedValueException('Missing or stale revision');
            }

            $time = now()->toImmutable();
            $current->forceFill([
                'external_id' => $data->id,
                'display_name' => is_string($data->name ?? null) ? $data->name : null,
                'likes' => $likes,
                'raw_payload' => $data,
                'revision' => $revision,
                'refresh_status' => 'succeeded',
                'failure_summary' => null,
                'last_success_at' => $time,
                'next_due_at' => $time->addHours(Profile::intervalHours($likes)),
            ])->save();
        });
    }

    private function fail(Profile $profile, Throwable $error, int $retry): bool
    {
        $reason = match (true) {
            $error instanceof ProcessTimedOutException => 'Fetch timed out',
            $error instanceof UnexpectedValueException => $error->getMessage() === 'Missing or stale revision' ? 'Missing or stale revision' : 'Invalid profile',
            $error instanceof \LogicException => 'Provider unavailable',
            is_int($error->getCode()) && $error->getCode() >= 400 && $error->getCode() < 600 => 'HTTP '.$error->getCode(),
            default => 'Refresh failed',
        };
        $updated = Profile::whereKey($profile->id)
            ->where('attempt_id', $profile->attempt_id)
            ->where('refresh_status', 'running')
            ->update([
                'refresh_status' => $retry ? 'queued' : 'failed',
                'queued_at' => $retry ? now() : null,
                'failure_summary' => $reason,
            ]);
        Log::warning('Profile refresh failed', ['profile' => $profile->id, 'scope' => $profile->scope, 'attempt_id' => $profile->attempt_id, 'reason' => $reason, 'retry_seconds' => $retry]);

        return $updated === 1;
    }
}
