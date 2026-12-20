<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use App\Profiles\Actions\TrackProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController
{
    public function store(Request $request, TrackProfile $track): RedirectResponse
    {
        $data = $request->validate(['username' => 'required|string']);
        $result = $track->execute($request->user(), $data['username']);

        return redirect()->route('dashboard')->with('notice', $result.' · '.$data['username']);
    }

    public function show(Request $request, string $username): View
    {
        $profile = $request->user()->profiles()->where('scope', Profile::activeScope())->where('username', $username)->firstOrFail();

        return view('profiles.show', compact('profile'));
    }
}
