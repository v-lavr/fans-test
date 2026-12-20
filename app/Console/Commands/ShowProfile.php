<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class ShowProfile extends Command
{
    protected $signature = 'profiles:show {username} {--raw}';

    public function handle(): int
    {
        $scope = Profile::activeScope();
        $profile = Profile::where('scope', $scope)->where('username', strtolower($this->argument('username')))->first();
        if (! $profile?->last_success_at) {
            $this->error($scope.' | No snapshot | '.($profile?->failure_summary ?? $profile?->refresh_status ?? 'unknown'));

            return self::FAILURE;
        }
        $data = $profile->only('scope', 'external_id', 'username', 'display_name', 'likes', 'attempt_id', 'revision', 'last_success_at', 'next_due_at', 'refresh_status', 'failure_summary');
        foreach (['photosCount', 'videosCount', 'mediasCount', 'postsCount'] as $key) {
            $data[$key] = $profile->raw_payload->$key ?? null;
        }
        if ($this->option('raw')) {
            $data['raw_payload'] = $profile->raw_payload;
        }
        $this->output->writeln(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
