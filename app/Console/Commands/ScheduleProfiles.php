<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Console\Command;

class ScheduleProfiles extends Command
{
    protected $signature = 'profiles:schedule';

    public function handle(): void
    {
        Profile::due()->has('users')->select('id')->withMin('users as account_id', 'users.id')
            ->where(function ($query) {
                $query->whereNull('refresh_status')->orWhere('refresh_status', 'succeeded')
                    ->orWhere(fn ($q) => $q->where('refresh_status', 'failed')->where('retry_at', '<=', now()));
            })->chunkById(100, function ($profiles) {
                foreach ($profiles as $profile) {
                    RefreshProfileJob::request($profile, (int) $profile->account_id);
                }
            });

        // Invalidate lost deliveries before the next scan can requeue the profile.
        $expired = ['refresh_status' => 'failed', 'dispatch_id' => null, 'queued_at' => null, 'retry_at' => now()];
        $scope = Profile::activeScope();
        Profile::where('scope', $scope)->where('refresh_status', 'running')
            ->where('last_attempt_at', '<', now()->subSeconds(config('profiles.running_expiry')))
            ->update($expired + ['failure_summary' => 'Refresh attempt expired']);

        $cutoff = now()->subSeconds(config('profiles.queue_expiry'));
        Profile::where('scope', $scope)->where('refresh_status', 'queued')
            ->where('queued_at', '<', $cutoff)
            ->where(fn ($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<', $cutoff))
            ->update($expired + ['failure_summary' => 'Queue delivery expired']);
    }
}
