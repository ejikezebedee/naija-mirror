<!doctype html>
<html lang="{{ config('site.language') }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('title', config('app.name'))</title>
<meta name="description" content="@yield('description', config('site.description'))">
@guest<meta name="nm-analytics" content="{{ route('analytics.hit', absolute: false) }}">
@endguest
<meta name="robots" content="@yield('robots', \App\Support\Robots::for(true, 'noindex,nofollow'))">
<link rel="canonical" href="@yield('canonical', url()->current())">
@include('partials.social-meta')
@include('partials.brand-head')
@stack('head')
<link rel="alternate" type="application/rss+xml" title="{{ config('app.name') }}" href="{{ route('feed') }}">
<link rel="stylesheet" href="{{ asset('assets/site.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/theme-init.js') }}?v={{ $assetVersion }}"></script>
<script src="{{ asset('assets/theme.js') }}?v={{ $assetVersion }}" defer></script>
<script src="{{ asset('assets/site.js') }}?v={{ $assetVersion }}" defer></script>
@yield('schema')
<meta name="mirror-csrf" content="{{ csrf_token() }}">
<link rel="stylesheet" href="{{ asset('assets/language.css') }}?v={{ $assetVersion }}">
<link rel="stylesheet" href="{{ asset('assets/network.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/language.js') }}?v={{ $assetVersion }}" defer></script>
</head>
<body class="mirror-edition">
{{-- No menu link to the podcast page before the first episode (App\Support\PodcastMenu). --}}
@php($podcastOpen = \App\Support\PodcastMenu::open())
@php($navRows = \App\Support\PodcastMenu::rows($navRows))
<a class="skip" href="#main">Skip to content</a>
@php($breakingBar = \App\Models\BreakingAlert::stillShowing(app(\App\Services\ContentCache::class)->remember('breaking-bar', fn () => \App\Models\BreakingAlert::forBar(), 60, 120)))
@if($breakingBar !== [])
<div class="breaking-bar" role="region" aria-label="Breaking news" data-area="Breaking news bar">
    <div class="wrap">
        @foreach($breakingBar as $alert)
            <p><strong class="breaking-label breaking-{{ $alert['level'] }}">{{ $alert['label'] }}</strong>
                @if(\App\Services\Newsroom\StaffPageText::mayLink($alert['url']))<a href="{{ $alert['url'] }}">{{ $alert['headline'] }}</a>@else{{ $alert['headline'] }}@endif</p>
        @endforeach
    </div>
</div>
@endif
@includeWhen(request()->is('shop', 'shop/*', 'cart') || request()->attributes->has(\App\Services\Shop\Contents::TRYING), 'partials.shop-bar')
<header class="wrap site-header" id="site-header">
    {{-- Phones only, and only with JavaScript: the rest of the header opens with Menu (site.js); without it all of it is shown.
         It stands first, so that Tab and a screen reader go from Menu forward into what it opened. --}}
    <div class="phone-tools">
        <a class="site-search-button" href="{{ route('search') }}" data-site-search aria-label="Search"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><circle cx="10.5" cy="10.5" r="6.5"/><path d="M15.5 15.5 21 21"/></svg></a>
        <button type="button" class="site-menu-button" data-site-menu aria-expanded="false" aria-controls="site-header"><i aria-hidden="true"></i><span>Menu</span></button>
    </div>
    <div class="topline">
        <span>{{ now()->setTimezone(config('site.display_timezone'))->format('l, j F Y') }}</span>
        <span class="edition">Nigeria · Africa · The World</span>
        @include('partials.social-links')
        <div class="tools">
            <a href="#newsletter">Newsletter</a>
            <button type="button" class="theme" data-theme-toggle aria-live="polite">Theme: system</button>
            @if(\App\Support\Members::open() && ! \App\Support\Members::current())<a class="member-link" href="{{ route('membership') }}">Become a member</a>@endif
            <a class="reader-link" href="{{ route('reader', isset($article) && $article instanceof \App\Models\Article && request()->routeIs('article') ? ['story' => $article->slug] : []) }}">{{ session('reader_hash') ? 'My account' : 'Sign in' }}</a>
        </div>
    </div>
    <div class="masthead">
        <a href="{{ route('home') }}" class="brand-logo">
            {{-- The official masthead, unchanged, in smaller files (audit brief P1 item 8): AVIF, then WebP, in three widths;
                 the PNG is only for browsers that read neither. The sizes match .masthead .brand-logo in site.css. --}}
            @php($logoSizes = '(max-width: 480px) 140px, (max-width: 800px) 175px, 205px')
            <picture class="logo-light"><source srcset="{{ asset('brand/logo-480.avif') }} 480w, {{ asset('brand/logo-720.avif') }} 720w, {{ asset('brand/logo.avif') }} 960w" sizes="{{ $logoSizes }}" type="image/avif"><source srcset="{{ asset('brand/logo-480.webp') }} 480w, {{ asset('brand/logo-720.webp') }} 720w, {{ asset('brand/logo.webp') }} 960w" sizes="{{ $logoSizes }}" type="image/webp"><img src="{{ asset('brand/logo.png') }}" width="960" height="276" alt="{{ config('app.name') }}, home"></picture>
            <picture class="logo-dark"><source srcset="{{ asset('brand/logo-dark-480.avif') }} 480w, {{ asset('brand/logo-dark-720.avif') }} 720w, {{ asset('brand/logo-dark.avif') }} 960w" sizes="{{ $logoSizes }}" type="image/avif"><source srcset="{{ asset('brand/logo-dark-480.webp') }} 480w, {{ asset('brand/logo-dark-720.webp') }} 720w, {{ asset('brand/logo-dark.webp') }} 960w" sizes="{{ $logoSizes }}" type="image/webp"><img src="{{ asset('brand/logo-dark.png') }}" width="960" height="276" alt="{{ config('app.name') }}, home" loading="lazy"></picture>
        </a>
        <p>{{ config('site.tagline') }}</p>
    </div>
    @include('partials.rooms-nav')
    {{-- Header navigation in two rows (config/navigation.php, App\Support\Navigation): row 1 the main sections, row 2
         the sub-sections of the section the reader is in. No JavaScript: on phones both rows scroll sideways. --}}
    @php($navHere = url()->current())
    @php($navCategory = isset($article) && $article instanceof \App\Models\Article ? $article->category : ((isset($category) && $category instanceof \App\Models\Category) ? $category : null))
    @php($navCurrent = \App\Support\Navigation::current($navRows, $navHere, $navCategory))
    @php($navActive = collect($navRows)->firstWhere('key', $navCurrent))
    <nav aria-label="Sections" class="nav nav-rows">
        <ul class="nav-row nav-primary">
            @foreach($navRows as $row)
                <li><a href="{{ $row['url'] }}" @if($row['key'] === $navCurrent) class="is-active" aria-current="{{ $row['url'] === $navHere ? 'page' : 'true' }}"@endif>{{ $row['label'] }}</a></li>
            @endforeach
        </ul>
        @if($navActive && $navActive['sub'] !== [])
            <ul class="nav-row nav-secondary" aria-label="{{ $navActive['label'] }}: sub-sections" data-nav-sub="{{ $navActive['key'] }}">
                @foreach($navActive['sub'] as $sub)
                    <li><a href="{{ $sub['url'] }}" @if($sub['url'] === $navHere) class="is-active" aria-current="page"@endif>{{ $sub['label'] }}</a></li>
                @endforeach
            </ul>
        @endif
    </nav>
    <div class="subline">
        <a class="kicker" href="{{ route('sections') }}">All sections</a>
        <form action="{{ route('search') }}" method="get" role="search">
            <label class="sr" for="site-search">Search articles</label>
            <input id="site-search" name="q" type="search" maxlength="120" placeholder="Search the Mirror" value="{{ is_string(request('q')) ? request('q') : '' }}">
            <button>Search</button>
        </form>
    </div>
    @unless(config('site.indexable'))
        <div class="notice">Development edition · Search indexing disabled</div>
    @endunless
    <div id="mirror-languages" @if(request()->is('shop', 'shop/*', 'cart', 'reader')) data-phrases="de" data-version="{{ $assetVersion }}" @endif data-codes="{{ implode(' ', config('languages.available')) }}" lang="en" translate="no" dir="ltr" hidden>
        <label for="edition-language">Language</label>
        <select id="edition-language" aria-label="Language"><option value="auto">Auto</option></select>
        <span role="status"></span>
        <button type="button" hidden>Original · English</button>
    </div>
</header>
<main id="main" class="wrap">
    @yield('content')
</main>
{{-- Newsletter band, on every page (the existing double opt-in sign-up). --}}
<section class="wrap newsletter newsletter-band" id="newsletter" aria-labelledby="newsletter-title">
    <div class="newsletter-copy">
        <h2 id="newsletter-title">The Mirror briefing</h2>
        <p class="muted">An editor’s selection of our reporting. Double opt-in, one-click unsubscribe.</p>
    </div>
    <div class="newsletter-form">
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
    </div>
</section>
<footer class="wrap footer">
    <div class="footer-brand">
        <a href="{{ route('home') }}" class="brand-logo footer-logo">
            <img class="logo-light" src="{{ asset('brand/logo-480.webp') }}" width="480" height="138" alt="{{ config('app.name') }}" loading="lazy">
            <img class="logo-dark" src="{{ asset('brand/logo-dark-480.webp') }}" width="480" height="138" alt="{{ config('app.name') }}" loading="lazy">
        </a>
        <p>{{ config('site.tagline') }}</p>
        @include('partials.social-links')
        @if($publisher['name'])<p class="muted">Published by {{ $publisher['name'] }}</p>@endif
    </div>
    {{-- Row 1: the sections (the header's, plus what is under "More"). Row 2: legal and help. Row 3: copyright. --}}
    <nav aria-label="Footer sections" class="footer-sections">
        @foreach(\App\Support\Navigation::footer($navRows) as $link)<a href="{{ $link['url'] }}">{{ $link['label'] }}</a>@endforeach
    </nav>
    <nav aria-label="Footer">
        <a href="{{ route('about') }}">About</a>
        @if(\App\Support\Members::open())<a href="{{ route('membership') }}">Membership</a>@endif
        <a href="{{ route('policy') }}">Editorial policy</a>
        <a href="{{ route('corrections') }}">Corrections</a>
        <a href="{{ route('contact') }}">Contact</a>
        <a href="{{ route('privacy') }}">Privacy</a>
        @if(\App\Services\Shop\Returns\Returns::inFooter())<a href="{{ route('shop.withdraw') }}">Withdraw from an order</a>@endif
        @if(\App\Models\ProductRecall::inFooter())<a href="{{ route('shop.recalls') }}">Product recalls</a>@endif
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
