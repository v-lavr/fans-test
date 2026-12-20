<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Models\User;
use App\Profiles\Actions\TrackProfile;
use Illuminate\Console\Command;

class FetchProfile extends Command
{
    protected $signature = 'profiles:fetch {username} {--user=}';

    public function handle(TrackProfile $track): int
    {
        $user = User::where('email', $this->option('user'))->first();
        if (! $user) {
            $this->error('Provide an existing local email with --user.');

            return self::FAILURE;
        }
        $name = strtolower(trim($this->argument('username')));
        $result = $track->execute($user, $name);
        $profile = $user->profiles()->where('scope', Profile::activeScope())->where('username', $name)->firstOrFail();
        $this->info("$result | $profile->scope | profile #$profile->id | $name | due ".($profile->next_due_at ?? 'now'));
        if ($result === 'Fresh') {
            return $this->call('profiles:show', ['username' => $name]);
        }

        return self::SUCCESS;
    }
}
