<?php

namespace App\Profiles\Actions;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class TrackProfile
{
    public function execute(User $user, string $username): string
    {
        $username = strtolower(trim($username));
        Validator::make(['username' => $username], ['username' => ['required', 'max:100', 'regex:/\A[a-z0-9_][a-z0-9_.-]*\z/']])->validate();
        $p = Profile::firstOrCreate(['scope' => Profile::activeScope(), 'username' => $username]);
        DB::table('profile_user')->insertOrIgnore(['profile_id' => $p->id, 'user_id' => $user->id]);
        if (! $p->isDue()) {
            return 'Fresh';
        }

        return RefreshProfileJob::request($p, $user->id) ? 'Queued' : 'Already pending';
    }
}
