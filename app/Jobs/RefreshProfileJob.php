<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Profiles\Actions\RefreshProfile;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 35;

    public int $uniqueFor = 300;

    public function __construct(public int $profileId, public ?int $accountId = null) {}

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function handle(RefreshProfile $refresh): void
    {
        $changed = Profile::whereKey($this->profileId)->where('scope', '!=', Profile::activeScope())->where('refresh_status', 'queued')
            ->update(['refresh_status' => 'failed', 'queued_at' => null, 'failure_summary' => 'Profile source changed']);
        if ($changed) {
            return;
        }

        $delay = $refresh->execute($this->profileId, $this->attempts(), $this->tries);
        $profile = Profile::find($this->profileId, ['attempt_id', 'refresh_status']);
        Log::info('Profile delivery', [
            'account' => $this->accountId ?? null, 'profile' => $this->profileId, 'job' => $this->job?->uuid(),
            'delivery' => $this->attempts(), 'attempt_id' => $profile?->attempt_id,
            'status' => $profile?->refresh_status, 'retry_seconds' => $delay,
        ]);
        if ($delay === 0) {
            $this->fail(new RuntimeException('Profile refresh failed'));
        } elseif ($delay !== null) {
            $this->release($delay);
        }
    }

    /** Pace new jobs per tracking account without spending worker attempts on throttling. */
    private static function dispatchDelay(int $accountId): int
    {
        $key = 'profiles:slots:'.$accountId;
        $rate = max(1, (int) config('profiles.jobs_per_second'));

        return Cache::lock($key.':lock', 5)->block(2, function () use ($key, $rate) {
            $now = now()->timestamp;
            $slot = max($now * $rate, (int) Cache::get($key, 0));
            $delay = intdiv($slot, $rate) - $now;
            Cache::put($key, $slot + 1, $delay + 2);

            return $delay;
        });
    }

    public static function request(Profile $profile, int $accountId): bool
    {
        // Reserve first: a rejected unique dispatch must never leave a false queued status.
        $job = new self($profile->id, $accountId);
        $lock = app(UniqueLock::class);
        if (! $lock->acquire($job)) {
            return false;
        }
        try {
            $reserved = Profile::due()->whereKey($profile->id)->where(function ($q) {
                $q->whereNull('refresh_status')->orWhereNotIn('refresh_status', ['queued', 'running']);
            })->update(['refresh_status' => 'queued', 'queued_at' => now()]);
            if (! $reserved) {
                $lock->release($job);

                return false;
            }
            $delay = self::dispatchDelay($accountId);
            if ($delay > 0) {
                $job->delay($delay);
            }
            Bus::dispatch($job);
        } catch (Throwable $e) {
            $lock->release($job);
            Profile::whereKey($profile->id)->where('refresh_status', 'queued')->update(['refresh_status' => 'failed', 'queued_at' => null, 'failure_summary' => 'Dispatch failed']);
            throw $e;
        }

        return true;
    }
}
