@extends('layouts.minimal')
@section('title', 'Newsroom sign in')
@section('content')
<h1>Newsroom sign in</h1>
@if($errors->any())<p role="alert" class="error">{{ $errors->first() }}</p>@endif
@if(session('message'))<p role="status" class="notice">{{ session('message') }}</p>@endif
<form method="post" action="{{ route('login') }}">
    @csrf
    <label>Email<input type="email" name="email" value="{{ old('email') }}" required autocomplete="username" maxlength="255"></label>
    <label>Password<input type="password" name="password" required autocomplete="current-password" maxlength="200"></label>
    <button class="primary">Continue</button>
</form>
<p class="muted">Staff accounts are created by invitation only. Lost your authenticator? Ask an administrator to reset it.</p>
@endsection
