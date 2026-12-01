@extends('layouts.admin')
@section('title', 'My account')
@push('head')<script src="{{ asset('assets/passkeys.js') }}" defer></script>@endpush
@section('content')
<div class="admin-heading"><div><div class="kicker">Account</div><h1>My account</h1><p>Your public byline profile appears on <a href="{{ $user->publicUrl() }}">your author page</a> once you have published work.</p></div></div>
<div class="editor-grid">
    <form class="panel" method="post" action="{{ route('admin.account.update') }}">
        @csrf @method('PUT')
        <h2>Byline profile</h2>
        <label>Name<input name="name" required maxlength="120" value="{{ old('name', $user->name) }}"></label>
        <label>Job title<input name="job_title" maxlength="120" value="{{ old('job_title', $user->job_title) }}"></label>
        <label>Short biography<textarea name="bio" rows="5" maxlength="2000">{{ old('bio', $user->bio) }}</textarea></label>
        <label>Public contact email (optional)<input type="email" name="public_email" maxlength="255" value="{{ old('public_email', $user->public_email) }}"></label>
        <label class="check"><input type="checkbox" name="notify_by_email" value="1" @checked(old('notify_by_email', $user->notify_by_email))> Email me copies of my newsroom notifications (assignments, reviews, complaints)</label>
        <fieldset class="bare">
            <legend>Professional links (https only)</legend>
            @for($i = 0; $i < 5; $i++)
                @php($link = ($user->profile_links ?? [])[$i] ?? ['label' => '', 'url' => ''])
                <div class="inline-form">
                    <label class="sr" for="link-label-{{ $i }}">Link {{ $i + 1 }} label</label><input id="link-label-{{ $i }}" name="links[{{ $i }}][label]" maxlength="40" placeholder="Label" value="{{ $link['label'] }}">
                    <label class="sr" for="link-url-{{ $i }}">Link {{ $i + 1 }} URL</label><input id="link-url-{{ $i }}" type="url" name="links[{{ $i }}][url]" maxlength="300" placeholder="https://" value="{{ $link['url'] }}">
                </div>
            @endfor
        </fieldset>
        <button class="primary">Save profile</button>
    </form>
    <div>
        <form class="panel" method="post" action="{{ route('admin.account.password') }}">
            @csrf
            <h2>Change password</h2>
            <label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>
            <label>New password (14+ characters)<input type="password" name="password" required minlength="14" maxlength="200" autocomplete="new-password"></label>
            <label>Confirm new password<input type="password" name="password_confirmation" required minlength="14" maxlength="200" autocomplete="new-password"></label>
            <button>Change password</button>
        </form>
        <div class="panel">
            <h2>Security</h2>
            <p>Two-step verification: <strong>{{ $user->hasMfa() ? 'On' : 'Off' }}</strong> · <a href="{{ route('admin.mfa.setup') }}">Manage</a></p>
            <form method="post" action="{{ route('admin.account.revoke') }}">@csrf
                @if($user->passkeys->isNotEmpty())<label class="check"><input type="checkbox" name="remove_passkeys" value="1"> Also remove all my passkeys</label>@endif
                <button>Sign out on every device</button></form>
        </div>
        <section class="panel" aria-labelledby="passkeys-heading">
            <h2 id="passkeys-heading">Passkeys</h2>
            <p>Sign in with your fingerprint, face or device PIN instead of typing a password and a code. A passkey only works on this site, so it cannot be phished. Your authenticator app stays as a backup.</p>
            <ul class="plain-list">@forelse($user->passkeys as $passkey)<li><strong>{{ $passkey->name }}</strong>
                <span class="muted">added {{ $passkey->created_at->format('j M Y') }}{{ $passkey->last_used_at ? ', last used '.$passkey->last_used_at->diffForHumans() : ', not used yet' }}</span>
                <form method="post" action="{{ route('admin.passkeys.destroy', $passkey) }}" class="inline-form">@csrf @method('delete')<button class="link-button">Remove</button></form></li>
            @empty<li class="muted">No passkeys yet.</li>@endforelse</ul>
            <form data-passkey-register data-options-url="{{ route('admin.passkeys.options') }}" data-store-url="{{ route('admin.passkeys.store') }}" hidden>
                @csrf
                <label>Name for this passkey<input name="name" maxlength="100" placeholder="e.g. My phone, Office laptop"></label>
                <label>Current password<input type="password" name="current_password" required autocomplete="current-password" maxlength="200"></label>
                <label>6-digit code from your authenticator app<input name="code" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7"></label>
                <p data-passkey-status role="status" class="notice" hidden></p>
                <button>Add a passkey</button>
            </form>
            <p data-passkey-unsupported class="muted">To add a passkey, use a browser that supports passkeys (current Chrome, Safari, Edge or Firefox) with JavaScript on.</p>
        </section>
    </div>
</div>
@endsection
