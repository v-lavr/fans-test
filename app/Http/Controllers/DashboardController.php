<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController
{
    public function __invoke(Request $request): View
    {
        $profiles = $request->user()->profiles()
            ->where('scope', Profile::activeScope())
            ->select(['profiles.id', 'username', 'display_name', 'refresh_status', 'likes', 'last_attempt_at', 'last_success_at', 'next_due_at', 'failure_summary'])
            ->orderByDesc('profiles.updated_at')
            ->orderBy('profiles.id')
            ->simplePaginate(20);

        return view('dashboard', compact('profiles'));
    }
}
