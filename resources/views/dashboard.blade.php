@extends('layout')
@section('title','My profiles')
@section('content')
<div class="bar"><div><span class="tag">{{ strtoupper(\App\Models\Profile::activeScope()) }}</span>
<h1>My profiles</h1><small>Latest refresh per profile · All times UTC</small></div>
<form method="post" action="/profiles" class="inline">@csrf
<input aria-label="OnlyFans username" placeholder="OnlyFans username" name="username" maxlength="100" required>
<button>Add profile</button></form></div>
<div class="box">
@if($profiles->isEmpty())
<div class="pad"><strong>No profiles yet</strong><p>Add a username above to queue the first refresh.</p></div>
@else
<table><thead><tr><th>Profile</th><th>Likes</th><th>Refresh</th><th>Last attempt</th><th>Last success</th><th>Next due</th></tr></thead>
<tbody>@foreach($profiles as $p)
<tr><td><a href="{{ route('profiles.show',$p->username) }}">{{ $p->display_name ?: $p->username }}</a><small>{{ '@'.$p->username }}</small></td>
<td>{{ is_null($p->likes) ? '—' : number_format($p->likes) }}</td>
<td><span class="tag {{ $p->refresh_status }}">{{ ucfirst($p->refresh_status ?? 'Pending') }}</span>
@if($p->refresh_status==='failed')<small>{{ $p->failure_summary }}</small>@endif</td>
@foreach(['last_attempt_at','last_success_at','next_due_at'] as $date)
<td><time>{{ $p->$date?->format('M j, H:i:s') ?? '—' }}</time></td>
@endforeach
</tr>@endforeach</tbody></table>
@endif</div>
<div class="bar"><a href="/dashboard">Refresh list</a>
@if($profiles->previousPageUrl())<a href="{{ $profiles->previousPageUrl() }}">Previous</a>@endif
@if($profiles->hasMorePages())<a href="{{ $profiles->nextPageUrl() }}">Next</a>@endif</div>
@endsection
