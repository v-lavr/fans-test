@extends('layout')
@section('title',$profile->username)
@section('content')
<a href="/dashboard">← My profiles</a>
<div class="box pad">
<span class="tag">{{ strtoupper($profile->scope) }}</span>
<span class="tag {{ $profile->refresh_status }}">{{ ucfirst($profile->refresh_status ?? 'Pending') }}</span>
<h1>{{ $profile->display_name ?: $profile->username }}</h1>
<p>{{ '@'.$profile->username }} · ID {{ $profile->external_id ?? '—' }}</p>
@if($profile->refresh_status==='failed')<div class="error">{{ $profile->failure_summary }}</div>@endif
@if(!$profile->last_success_at)<p>No saved snapshot yet.</p>
@else
<div class="stats">
@foreach(['Likes'=>$profile->likes,'Posts'=>$profile->raw_payload->postsCount??null,'Photos'=>$profile->raw_payload->photosCount??null,'Videos'=>$profile->raw_payload->videosCount??null,'Audio'=>$profile->raw_payload->audiosCount??null,'Media'=>$profile->raw_payload->mediasCount??null] as $label=>$value)
<div><small>{{ $label }}</small><strong>{{ is_int($value)?number_format($value):'—' }}</strong></div>
@endforeach</div>
@endif
</div>
<div class="box pad stats">
@foreach(['Last attempt'=>'last_attempt_at','Last success'=>'last_success_at','Next due'=>'next_due_at'] as $label=>$key)
<div><small>{{ $label }} · UTC</small>{{ $profile->$key?->format('Y-m-d H:i:s') ?? '—' }}</div>
@endforeach
</div>
@endsection
