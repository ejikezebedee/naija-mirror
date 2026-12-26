@extends('layouts.public')
@section('title', (session('reader_hash') ? 'My account' : 'Reader sign-in').' | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="reader-panel" aria-labelledby="reader-title">
    <p class="kicker">The Naija Mirror · Readers</p>
    @if(session('reader_hash'))
        <h1 id="reader-title">My account</h1>
        <p>You’re signed in. Your comments still follow our moderation rules.</p>
        @if(session('reader_name') && ! \App\Services\Shop\Customers::ready())<p>Your last display name was <strong>{{ session('reader_name') }}</strong>. You can change it when you comment.</p>@endif
        @if(session('account'))<p role="status" class="notice">{{ session('account') }}</p>@endif
        @if($errors->account->any())<p role="alert" class="error">{{ $errors->account->first() }}</p>@endif
        @if(session('membership'))<p role="status" class="notice">{{ session('membership') }}</p>@endif
        @if($errors->membership->any())<p role="alert" class="error">{{ $errors->membership->first() }}</p>@endif
        @if($mine = \App\Support\Members::current())
            <h2>Membership</h2>
            <p>You are a member until <strong>{{ $mine->ends_at->format('j F Y') }}</strong>. {{ $mine->renews ? 'It renews by itself until you stop it.' : 'It does not renew.' }}</p>
            @if($mine->renews)<form action="{{ route('membership.stop') }}" method="post">@csrf<button type="submit">Stop the renewal</button></form>@endif
        @elseif(\App\Support\Members::renewing())
            <h2>Membership</h2>
            <p>Your last renewal was not paid. The payment company may try your card again, unless you stop it.</p>
            <form action="{{ route('membership.stop') }}" method="post">@csrf<button type="submit">Stop the renewal</button></form>
        @elseif(\App\Support\Members::open())
            <h2>Membership</h2>
            <p>This email address has no membership now. <a href="{{ route('membership') }}">Become a member</a></p>
        @endif
        @section('account-parts')
        @include('partials.reader-news')
        @include('partials.reader-orders')
        @include('partials.reader-returns')
        @include('partials.reader-tickets')
        @include('partials.reader-company')
        @includeWhen(\App\Services\Shop\Customers::ready() && \App\Support\Shop::enabled(), 'partials.reader-rewards')
        @includeWhen(\App\Models\ShopWish::open() && \App\Support\Shop::enabled(), 'partials.reader-wishes')
        @include('partials.reader-designs')
        @includeWhen(\App\Services\Shop\Customers::ready(), 'partials.reader-reminder')
        @includeWhen(\App\Services\Shop\Customers::ready(), 'partials.reader-account')
        @stop
        @php(preg_match_all('~<h2 id="([a-z-]+)">([^<]+)</h2>~', $parts = $__env->yieldContent('account-parts'), $found, PREG_SET_ORDER))
        {{-- Only when the page is long: straight to a part of it. --}}
        @if(count($found) > 3)<nav class="account-nav" aria-label="My account"><ul>@foreach($found as [, $id, $title])<li><a href="#{{ $id }}">{!! $title !!}</a></li>@endforeach</ul></nav>@endif
        {!! $parts !!}
        <p><a href="{{ route('home') }}">Read the front page →</a></p>
        <form action="{{ route('reader.logout') }}" method="post">@csrf
            <button type="submit">Sign out</button>
        </form>
    @else
        <h1 id="reader-title">{{ $checking ? 'Check your email' : (session('reader_order') ? 'Confirm your email address' : 'Sign in or join free') }}</h1>
        @if(session('membership'))<p role="status" class="notice">{{ session('membership') }}</p>@endif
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
            @if(session('reader_order'))<p>Before you pay, enter the address you gave for your membership again. We email you a code, so you can always sign in and stop the renewal.</p>
            @else<p>Read every story and join the discussion. We’ll email you a one-time code. Your first sign-in creates your reader profile.</p>@endif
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
