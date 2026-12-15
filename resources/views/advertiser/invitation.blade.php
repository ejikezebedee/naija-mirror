@extends('layouts.minimal')
@section('title', 'Advertiser account')
@section('content')
<h1>Open your advertiser account</h1>
<p>You have been invited to manage advertising for <strong>{{ $invitation->advertiser->name }}</strong> on The Naija Mirror, using <strong>{{ $invitation->email }}</strong>. This invitation expires {{ $invitation->expires_at->format('j F Y, H:i') }} UTC.</p>
<p>The advertiser portal shows only your own company's campaigns, adverts, reports and invoices. Every campaign and advert is checked by our advertising team before it appears, and our journalism is kept separate from advertising.</p>
@if($errors->any())<div role="alert" class="error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<form method="post" action="{{ route('advertiser.invitations.show', $token) }}">
    @csrf
    <label>Your name<input name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name"></label>
    <label>Password (at least 14 characters)<input type="password" name="password" required minlength="14" maxlength="200" autocomplete="new-password"></label>
    <label>Confirm password<input type="password" name="password_confirmation" required minlength="14" maxlength="200" autocomplete="new-password"></label>
    <label class="check"><input type="checkbox" name="terms" value="1" required @checked(old('terms'))> I act for {{ $invitation->advertiser->name }}, and our adverts will be lawful, truthful and our own to use.</label>
    <button class="primary">Create account</button>
</form>
<p class="muted">Next you will set up an authenticator app. Two-step verification is required for every account.</p>
@endsection
