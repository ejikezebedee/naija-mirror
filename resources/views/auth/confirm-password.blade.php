@extends('layouts.minimal')
@section('title', 'Confirm your password')
@section('content')
<h1>Confirm your password</h1>
<p>You are changing how you sign in. Type your password again to continue.</p>
@if($errors->any())<p role="alert" class="error">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ route('password.confirm') }}">
    @csrf
    <label>Password
        <input type="password" name="password" required autocomplete="current-password" maxlength="200" autofocus>
    </label>
    <button class="primary">Confirm</button>
</form>
@endsection
