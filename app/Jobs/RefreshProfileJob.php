<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Profiles\Actions\RefreshProfile;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $maxExceptions = 1;

    public ?string $dispatchId = null;

    public function __construct(public int $profileId, public ?int $accountId = null)
    {
        $this->timeout = config('profiles.job_timeout');
        $this->dispatchId = (string) Str::uuid();
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(config('profiles.queue_expiry'));
    }

    private function accountDelay(string $phase): int
    {
        $rate = max(1, (int) config('profiles.jobs_per_second'));
        $position = RateLimiter::increment("profiles:$phase:$this->accountId:".now()->timestamp, 2);

        return min(60, intdiv($position - 1, $rate));
    }

    public function handle(RefreshProfile $refresh): void
    {
        $delay = $this->accountDelay('execute');
        if ($delay > 0) {
            $this->release($delay);

            return;
        }

        $profile = $refresh->execute($this->profileId, $this->dispatchId);
        if (! $profile) {
            return;
        }

        $retry = $profile->refresh_status === 'queued';
        Log::info('Profile delivery', [
            'account' => $this->accountId, 'profile' => $this->profileId, 'job' => $this->job?->uuid(),
            'delivery' => $this->attempts(), 'attempt_id' => $profile->attempt_id,
            'status' => $profile->refresh_status, 'reason' => $profile->failure_summary,
            'retry_seconds' => $retry ? $profile->retry_at->timestamp - now()->timestamp : null,
        ]);
        if ($retry) {
            $this->release($profile->retry_at);
        } elseif ($profile->refresh_status === 'failed') {
            $this->fail(new RuntimeException($profile->failure_summary));
        }
    }

    public static function request(Profile $profile, int $accountId): bool
    {
        $job = new self($profile->id, $accountId);
        // Only one caller can change an eligible row to queued.
        $reserved = Profile::due()->whereKey($profile->id)->where(function ($query) {
            $query->whereNull('refresh_status')->orWhereNotIn('refresh_status', ['queued', 'running']);
        })->update([
            'refresh_status' => 'queued', 'queued_at' => now(), 'retry_at' => null,
            'dispatch_id' => $job->dispatchId, 'fetch_attempts' => 0,
        ]);
        if (! $reserved) {
            return false;
        }

        try {
            // Spread bursts before they enter Redis. Recheck at execution after downtime and retries.
            $delay = $job->accountDelay('dispatch');
            if ($delay > 0) {
                $job->delay($delay);
            }
            Bus::dispatch($job);
        } catch (Throwable $error) {
            $job->failed($error);
            throw $error;
        }

        return true;
    }

    public function failed(?Throwable $error): void
    {
        Profile::whereKey($this->profileId)->where('dispatch_id', $this->dispatchId)
            ->whereIn('refresh_status', ['queued', 'running'])
            ->update([
                'refresh_status' => 'failed', 'queued_at' => null, 'retry_at' => now()->addHour(),
                'failure_summary' => 'Delivery failed', 'dispatch_id' => null,
            ]);
    }
}
