<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Advertiser portal') | {{ config('app.name') }}</title>
@include('partials.brand-head')
<link rel="stylesheet" href="{{ asset('assets/site.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/theme-init.js') }}?v={{ $assetVersion }}"></script>
<script src="{{ asset('assets/theme.js') }}?v={{ $assetVersion }}" defer></script>
</head>
{{-- The advertiser portal: same look as the newsroom screens, but only the advertiser's own pages. --}}
<body class="admin-body">
<a class="skip" href="#main">Skip to content</a>
<div class="admin-shell">
    <aside class="admin-sidebar">
        <a class="admin-logo" href="{{ route('advertiser.dashboard') }}"><img src="{{ asset('brand/logo-dark-480.webp') }}" width="480" height="138" alt="{{ config('app.name') }} advertiser portal"></a>
        <small>ADVERTISER PORTAL</small>
        @php($u = auth()->user())
        @php($portalAdvertiser = request()->attributes->get(\App\Http\Middleware\AdvertiserAccess::ATTRIBUTE))
        <nav aria-label="Advertiser portal navigation">
            <span class="nav-group">{{ $portalAdvertiser?->name }}</span>
            <a href="{{ route('advertiser.dashboard') }}" @if(request()->routeIs('advertiser.dashboard')) aria-current="page" @endif>Campaigns</a>
            <a href="{{ route('advertiser.campaigns.create') }}" @if(request()->routeIs('advertiser.campaigns.create')) aria-current="page" @endif>Book a campaign</a>
            <a href="{{ route('advertiser.sponsored') }}" @if(request()->routeIs('advertiser.sponsored*')) aria-current="page" @endif>Sponsored articles</a>
            <a href="{{ route('advertiser.invoices') }}" @if(request()->routeIs('advertiser.invoices*')) aria-current="page" @endif>Invoices</a>
            <a href="{{ route('advertiser.security') }}" @if(request()->routeIs('advertiser.security*')) aria-current="page" @endif>Sign-in security</a>
            <a href="{{ route('home') }}">View the website ↗</a>
        </nav>
        <form method="post" action="{{ route('logout') }}">@csrf<button>Sign out</button></form>
    </aside>
    <main id="main" class="admin-main">
        <div class="admin-top">
            <span>{{ $u->name }} · {{ $u->role->label() }}</span>
            <button type="button" data-theme-toggle aria-live="polite">Theme: system</button>
        </div>
        @if(session('message'))<div role="status" class="notice">{{ session('message') }}</div>@endif
        @if($errors->any())
            <div role="alert" class="error">
                <strong>Please correct the following:</strong>
                <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif
        @yield('content')
    </main>
</div>
</body>
</html>
