<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Profiles\Actions\RefreshProfile;
use Illuminate\Console\Command;

class ScheduleProfiles extends Command
{
    protected $signature = 'profiles:schedule';

    public function handle(): void
    {
        Profile::due()->has('users')->select('id')->withMin('users as account_id', 'users.id')
            ->where(function ($query) {
                $query->whereNull('refresh_status')
                    ->orWhere(function ($query) {
                        $query->where('refresh_status', 'failed')->where('updated_at', '<=', now()->subHour());
                    })
                    ->orWhere('refresh_status', 'succeeded');
            })->chunkById(100, function ($profiles) {
                foreach ($profiles as $profile) {
                    RefreshProfileJob::request($profile, (int) $profile->account_id);
                }
            });
        // Clean up after scanning so expired attempts aren't requeued in the same pass.
        Profile::where('scope', Profile::activeScope())->where('refresh_status', 'running')
            ->where('last_attempt_at', '<', now()->subSeconds(RefreshProfile::EXPIRY_SECONDS))
            ->update(['refresh_status' => 'failed', 'failure_summary' => 'Refresh attempt expired']);
    }
}
