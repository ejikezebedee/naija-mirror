@extends('layouts.admin')
@section('title', 'My account')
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
            <form method="post" action="{{ route('admin.account.revoke') }}">@csrf<button>Sign out on every device</button></form>
        </div>
    </div>
</div>
@endsection
