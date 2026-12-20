<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Profiles\Actions\RefreshProfile;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Throwable;

class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 35;

    public int $uniqueFor = 90;

    public function __construct(public int $profileId) {}

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function handle(RefreshProfile $refresh): void
    {
        $changed = Profile::whereKey($this->profileId)->where('scope', '!=', Profile::activeScope())->where('refresh_status', 'queued')
            ->update(['refresh_status' => 'failed', 'queued_at' => null, 'failure_summary' => 'Profile source changed']);
        if (! $changed) {
            $refresh->execute($this->profileId);
        }
    }

    public static function request(Profile $profile): bool
    {
        // Reserve first: a rejected unique dispatch must never leave a false queued status.
        $job = new self($profile->id);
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
            Bus::dispatch($job);
        } catch (Throwable $e) {
            $lock->release($job);
            Profile::whereKey($profile->id)->where('refresh_status', 'queued')->update(['refresh_status' => 'failed', 'queued_at' => null, 'failure_summary' => 'Dispatch failed']);
            throw $e;
        }

        return true;
    }
}
