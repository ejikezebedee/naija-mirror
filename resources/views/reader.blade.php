@extends('layouts.public')
@section('title', 'Reader sign-in | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="reader-panel" aria-labelledby="reader-title">
    <p class="kicker">The Naija Mirror · Readers</p>
    @if(session('reader_hash'))
        <h1 id="reader-title">My account</h1>
        <p>You’re signed in. Your comments still follow our moderation rules.</p>
        @if(session('reader_name'))<p>Your last display name was <strong>{{ session('reader_name') }}</strong>. You can change it when you comment.</p>@endif
        <p><a href="{{ route('home') }}">Read the front page →</a></p>
        <form action="{{ route('reader.logout') }}" method="post">@csrf
            <button type="submit">Sign out</button>
        </form>
    @else
        <h1 id="reader-title">{{ $checking ? 'Check your email' : 'Sign in or join free' }}</h1>
        @if($errors->reader->any())
            <p role="alert" class="error">{{ $errors->reader->first() }}</p>
        @endif
        @if($checking)
            <p>Enter the eight-digit code we sent you. It expires in 10 minutes and works only in this browser.</p>
            <form method="post" action="{{ route('reader.verify') }}">
                @csrf
                <label for="reader-code">Sign-in code</label>
                <input id="reader-code" name="code" type="text" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="one-time-code" required>
                <button type="submit">Sign in</button>
            </form>
            <a href="{{ route('reader', ['change' => 1, 'story' => $story]) }}">Use another email or request a new code</a>
        @else
            <p>Read every story and join the discussion. We’ll email you a one-time code. Your first sign-in creates your reader profile.</p>
            <form method="post" action="{{ route('reader.send') }}">
                @csrf
                @if($story)<input type="hidden" name="story" value="{{ $story }}">@endif
                <label for="reader-email">Email address</label>
                <input id="reader-email" type="email" name="address" maxlength="255" autocomplete="email" required placeholder="you@example.com">
                <button type="submit">Email me a code</button>
            </form>
            <p class="muted">We save a one-way code for your email and your last comment display name. Signing in won’t subscribe you to newsletters. <a href="{{ route('privacy') }}">Privacy</a></p>
        @endif
        <a class="reader-back" href="{{ $story ? route('article', $story) : route('home') }}">Continue reading</a>
    @endif
</section>
@endsection
