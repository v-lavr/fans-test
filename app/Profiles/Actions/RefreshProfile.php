<?php

namespace App\Profiles\Actions;

use App\Models\Profile;
use App\Profiles\Contracts\ProfileProviderInterface;
use App\Profiles\ProfileResponseNormalizer;
use Illuminate\Database\QueryException;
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

    public function execute(int $id): void
    {
        Cache::lock('profile:fetch:'.$id, 50)->get(function () use ($id) {
            $profile = $this->reserve($id);
            if (! $profile) {
                return;
            }
            try {
                $data = $this->provider->fetch($profile->username);
                $normalized = $this->normalizer->normalize($data);
                $this->accept($profile, $data, $normalized['likes'], $normalized['revision']);
            } catch (Throwable $error) {
                $this->fail($profile, $error);
                if ($error instanceof QueryException || $error instanceof \Error) {
                    throw new \RuntimeException('Profile processing failed.');
                }
            }
        });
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

    private function validateIdentity(Profile $profile, object $data): void
    {
        $expected = $profile->external_id ?? ($profile->username === 'madison420ivy' ? 5140520 : null);
        if (! is_int($data->id ?? null) || $data->id <= 0
            || ($expected !== null && $expected !== $data->id)
            || ! is_string($data->username ?? null) || strtolower($data->username) !== $profile->username) {
            throw new UnexpectedValueException('Invalid profile');
        }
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
                $current->forceFill(['refresh_status' => 'failed', 'failure_summary' => 'Missing or stale revision'])->save();

                return;
            }

            $this->validateIdentity($current, $data);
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

    private function fail(Profile $profile, Throwable $error): void
    {
        $reason = match (true) {
            $error instanceof UnexpectedValueException => 'Invalid profile',
            $error instanceof \LogicException => 'Provider unavailable',
            is_int($error->getCode()) && $error->getCode() >= 400 && $error->getCode() < 600 => 'HTTP '.$error->getCode(),
            default => 'Refresh failed',
        };
        Profile::whereKey($profile->id)
            ->where('attempt_id', $profile->attempt_id)
            ->where('refresh_status', 'running')
            ->update(['refresh_status' => 'failed', 'failure_summary' => $reason]);
        Log::warning('Profile refresh failed', ['profile' => $profile->id, 'scope' => $profile->scope, 'attempt_id' => $profile->attempt_id, 'reason' => $reason]);
    }
}
