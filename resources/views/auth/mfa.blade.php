@extends('layouts.minimal')
@section('title', 'Verify sign in')
@section('content')
<h1>Verify it’s you</h1>
@if($errors->any())<p role="alert" class="error">{{ $errors->first() }}</p>@endif
@if($hasPasskeys ?? false)
<form data-passkey-login data-options-url="{{ route('login.mfa.passkey.options') }}" data-verify-url="{{ route('login.mfa.passkey') }}" hidden>
    @csrf
    <button type="submit" class="primary">Use my passkey</button>
    <p data-passkey-status role="status" class="notice" hidden></p>
    <p class="muted">or enter a code:</p>
</form>
<script src="{{ asset('assets/passkeys.js') }}" defer></script>
@endif
<form method="post" action="{{ route('login.mfa') }}">
    @csrf
    <label>6-digit code from your authenticator app
        <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" autofocus>
    </label>
    <button class="primary">Verify</button>
    <details>
        <summary>Use a recovery code instead</summary>
        <label>Recovery code<input name="recovery_code" autocomplete="off" maxlength="20"></label>
        <button>Verify with recovery code</button>
    </details>
</form>
@endsection
