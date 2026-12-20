@extends('layout')
@section('title','Sign in')
@section('content')
<form method="post" action="/login" class="box login">@csrf
<h1>Sign in</h1><p>Use your local FansAPI account.</p>
<label>Email<input type="email" name="email" value="{{ old('email') }}" required autocomplete="username"></label>
<label>Password<input type="password" name="password" required autocomplete="current-password"></label>
<button>Sign in</button></form>
@endsection
