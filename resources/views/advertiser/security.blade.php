@extends('layouts.advertiser')
@section('title', 'Sign-in security')
@section('content')
<div class="admin-heading"><div><div class="kicker">Account / Security</div><h1>Two-step verification</h1><p>Every advertiser account uses an authenticator app (for example a TOTP app on your phone), as our staff do.</p></div></div>
@if($recoveryCodes)
    <div class="panel notice-strong" role="status">
        <h2>Your recovery codes</h2>
        <p>Each code works once if you lose your phone. Store them in a password manager or print them. They will not be shown again.</p>
        <ul class="codes">@foreach($recoveryCodes as $code)<li><code>{{ $code }}</code></li>@endforeach</ul>
    </div>
@endif
<div class="editor-grid">
    <div class="panel">
        <h2>{{ $enrolled ? 'Replace your authenticator' : 'Set up your authenticator' }}</h2>
        <ol>
            <li>Open your authenticator app and add an account.</li>
            <li>Scan this code, or enter the key manually.</li>
            <li>Enter the 6-digit code the app shows.</li>
        </ol>
        <div class="qr" role="img" aria-label="QR code for your authenticator app">{!! $qr !!}</div>
        <p>Key: <code class="secret">{{ $secret }}</code></p>
        <form method="post" action="{{ route('advertiser.security.confirm') }}">
            @csrf
            <label>6-digit code<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required></label>
            @if($enrolled)<label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>@endif
            <button class="primary">{{ $enrolled ? 'Replace authenticator' : 'Turn on two-step verification' }}</button>
        </form>
    </div>
    @if($enrolled)
        <form class="panel" method="post" action="{{ route('advertiser.security.recovery') }}">
            @csrf
            <h2>Recovery codes</h2>
            <p>{{ $remainingRecovery }} unused recovery code(s) remain.</p>
            <label>Current password<input type="password" name="password" required autocomplete="current-password"></label>
            <button>Generate new recovery codes</button>
        </form>
    @endif
</div>
@endsection
