<!doctype html>
<html lang="{{ config('site.language') }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('title', config('app.name'))</title>
<meta name="description" content="@yield('description', config('site.description'))">
@guest<meta name="nm-analytics" content="{{ route('analytics.hit', absolute: false) }}">
@endguest
<meta name="robots" content="@yield('robots', config('site.indexable') ? 'index,follow,max-image-preview:large' : 'noindex,nofollow')">
<link rel="canonical" href="@yield('canonical', url()->current())">
<meta property="og:site_name" content="{{ config('app.name') }}">
<meta property="og:locale" content="en_NG">
<meta property="og:title" content="@yield('title', config('app.name'))">
<meta property="og:description" content="@yield('description', config('site.description'))">
<meta property="og:url" content="@yield('canonical', url()->current())">
<meta property="og:type" content="@yield('ogtype', 'website')">
<meta name="twitter:card" content="summary_large_image">
@hasSection('ogimage')
@yield('ogimage')
@else
<meta property="og:image" content="{{ asset('brand/og-default.jpg') }}">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="{{ config('app.name') }} logo">
@endif
@yield('social')
@include('partials.brand-head')
@stack('head')
<link rel="alternate" type="application/rss+xml" title="{{ config('app.name') }}" href="{{ route('feed') }}">
<link rel="stylesheet" href="{{ asset('assets/site.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/theme-init.js') }}?v={{ $assetVersion }}"></script>
<script src="{{ asset('assets/theme.js') }}?v={{ $assetVersion }}" defer></script>
<script src="{{ asset('assets/site.js') }}?v={{ $assetVersion }}" defer></script>
@yield('schema')
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
@php($breakingBar = \App\Models\BreakingAlert::stillShowing(app(\App\Services\ContentCache::class)->remember('breaking-bar', fn () => \App\Models\BreakingAlert::forBar(), 60, 120)))
@if($breakingBar !== [])
<div class="breaking-bar" role="region" aria-label="Breaking news" data-area="Breaking news bar">
    <div class="wrap">
        @foreach($breakingBar as $alert)
            <p><strong class="breaking-label breaking-{{ $alert['level'] }}">{{ $alert['label'] }}</strong>
                @if($alert['url'])<a href="{{ $alert['url'] }}">{{ $alert['headline'] }}</a>@else{{ $alert['headline'] }}@endif</p>
        @endforeach
    </div>
</div>
@endif
<header class="wrap site-header">
    <div class="topline">
        <span>{{ now()->setTimezone(config('site.display_timezone'))->format('l, j F Y') }}</span>
        <span class="edition">Nigeria · Africa · The World</span>
        <div class="tools">
            <a href="#newsletter">Newsletter</a>
            <button type="button" class="theme" data-theme-toggle aria-live="polite">Theme: system</button>
        </div>
    </div>
    <div class="masthead">
        <a href="{{ route('home') }}" class="brand-logo">
            <picture class="logo-light"><source srcset="{{ asset('brand/logo-480.webp') }} 480w, {{ asset('brand/logo.webp') }} 960w" sizes="(max-width: 720px) 88vw, 520px" type="image/webp"><img src="{{ asset('brand/logo.png') }}" width="960" height="276" alt="{{ config('app.name') }}, home"></picture>
            <picture class="logo-dark"><source srcset="{{ asset('brand/logo-dark-480.webp') }} 480w, {{ asset('brand/logo-dark.webp') }} 960w" sizes="(max-width: 720px) 88vw, 520px" type="image/webp"><img src="{{ asset('brand/logo-dark.png') }}" width="960" height="276" alt="{{ config('app.name') }}, home" loading="lazy"></picture>
        </a>
        <p>{{ config('site.tagline') }}</p>
    </div>
    {{-- Header menu (config/navigation.php). Disclosure pattern: each group is a link plus a button that opens its
         sub-menu (public/assets/site.js). Without JavaScript the buttons stay hidden and each group's link goes to a
         page that lists its sections. On phones the "Menu" button folds the whole list away. --}}
    <nav aria-label="Sections" class="nav" data-nav>
        <button type="button" class="nav-menu-button" aria-expanded="false" aria-controls="nav-list" hidden>Menu</button>
        <ul class="nav-list" id="nav-list">
            @foreach($navGroups as $nav)
                @php($current = url()->current() === $nav['url'] || collect($nav['items'] ?? [])->contains('url', url()->current()))
                <li class="nav-item{{ isset($nav['items']) ? ' nav-has-sub' : '' }}">
                    <a href="{{ $nav['url'] }}" @if(url()->current() === $nav['url']) aria-current="page" @elseif($current) class="nav-current" @endif>{{ $nav['label'] }}</a>
                    @isset($nav['items'])
                        <button type="button" class="nav-toggle" aria-expanded="false" aria-controls="nav-sub-{{ $nav['key'] }}" hidden><span class="sr">{{ $nav['label'] }}: show sections</span></button>
                        <ul class="nav-sub" id="nav-sub-{{ $nav['key'] }}" hidden>
                            @foreach($nav['items'] as $sub)
                                <li><a href="{{ $sub['url'] }}" @if(url()->current() === $sub['url']) aria-current="page" @endif>{{ $sub['label'] }}</a></li>
                            @endforeach
                        </ul>
                    @endisset
                </li>
            @endforeach
        </ul>
    </nav>
    <div class="subline">
        <span class="kicker">The independent edition</span>
        <form action="{{ route('search') }}" method="get" role="search">
            <label class="sr" for="site-search">Search articles</label>
            <input id="site-search" name="q" type="search" maxlength="120" placeholder="Search the Mirror" value="{{ is_string(request('q')) ? request('q') : '' }}">
            <button>Search</button>
        </form>
    </div>
    @unless(config('site.indexable'))
        <div class="notice">Development edition · Search indexing disabled</div>
    @endunless
</header>
<main id="main" class="wrap">
    @yield('content')
</main>
<footer class="wrap footer">
    <div class="footer-brand">
        <a href="{{ route('home') }}" class="brand-logo footer-logo">
            <img class="logo-light" src="{{ asset('brand/logo-480.webp') }}" width="480" height="138" alt="{{ config('app.name') }}" loading="lazy">
            <img class="logo-dark" src="{{ asset('brand/logo-dark-480.webp') }}" width="480" height="138" alt="{{ config('app.name') }}" loading="lazy">
        </a>
        <p>{{ config('site.tagline') }}</p>
        @if($publisher['name'])<p class="muted">Published by {{ $publisher['name'] }}</p>@endif
    </div>
    <section class="newsletter" id="newsletter" aria-labelledby="newsletter-title">
        <h2 id="newsletter-title">The Mirror briefing</h2>
        <p class="muted">An editor’s selection of our reporting. Double opt-in, one-click unsubscribe.</p>
        <form method="post" action="{{ route('newsletter.subscribe') }}">
            @csrf
            <label class="sr" for="newsletter-email">Email address</label>
            <div class="inline-form">
                <input id="newsletter-email" type="email" name="email" required maxlength="255" autocomplete="email" placeholder="you@example.com">
                <button>Subscribe</button>
            </div>
            <div class="hp" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
            <p class="muted">We use your email only to send the briefing. See our <a href="{{ route('privacy') }}">privacy notice</a>.</p>
        </form>
        @if(session('newsletter'))<p role="status" class="notice">{{ session('newsletter') }}</p>@endif
        @error('email', 'newsletter')<p role="alert" class="error">{{ $message }}</p>@enderror
    </section>
    <nav aria-label="Footer">
        <a href="{{ route('about') }}">About</a>
        <a href="{{ route('policy') }}">Editorial policy</a>
        <a href="{{ route('corrections') }}">Corrections</a>
        <a href="{{ route('contact') }}">Contact</a>
        <a href="{{ route('privacy') }}">Privacy</a>
        <a href="{{ route('politics.data') }}">Political database</a>
        <a href="{{ route('feed') }}">RSS</a>
        <a href="{{ route('cookies') }}">Cookie settings</a>
    </nav>
    <small>© {{ now()->year }} {{ $publisher['name'] ?: config('app.name') }}</small>
</footer>
@if($consentRequired)
<div class="consent" data-consent hidden role="dialog" aria-modal="false" aria-labelledby="consent-title">
    <h2 id="consent-title">Your choices</h2>
    <p>We use essential cookies to run this site. With your permission we would also use analytics cookies to understand which reporting is read. Nothing optional loads until you choose. You can change your choice at any time in <a href="{{ route('cookies') }}">Cookie settings</a>.</p>
    <div class="consent-actions">
        <button type="button" data-consent-choice="reject">Essential only</button>
        <button type="button" class="primary" data-consent-choice="accept">Accept analytics</button>
    </div>
</div>
<script type="application/json" id="consent-config">{!! json_encode(['ga4' => config('services.ga4_measurement_id')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endif
</body>
</html>
