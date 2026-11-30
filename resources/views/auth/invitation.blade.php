@extends('layouts.minimal')
@section('title', 'Join the newsroom')
@section('content')
<h1>Join the newsroom</h1>
<p>You have been invited to join as <strong>{{ $invitation->role->label() }}</strong> using <strong>{{ $invitation->email }}</strong>. This invitation expires {{ $invitation->expires_at->format('j F Y, H:i') }} UTC.</p>
@if($errors->any())<div role="alert" class="error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<form method="post" action="{{ route('invitations.show', $token) }}">
    @csrf
    <label>Your name (as it will appear on bylines)<input name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name"></label>
    <label>Password (at least 14 characters)<input type="password" name="password" required minlength="14" maxlength="200" autocomplete="new-password"></label>
    <label>Confirm password<input type="password" name="password_confirmation" required minlength="14" maxlength="200" autocomplete="new-password"></label>
    <button class="primary">Create account</button>
</form>
<p class="muted">Next you will set up an authenticator app. Two-step verification is required for all staff.</p>
@endsection
