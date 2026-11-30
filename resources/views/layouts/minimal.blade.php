<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>@yield('title') | The Naija Mirror</title>
@include('partials.brand-head')
<link rel="stylesheet" href="{{ asset('assets/site.css') }}">
<script src="{{ asset('assets/theme-init.js') }}"></script>
<script src="{{ asset('assets/theme.js') }}" defer></script>
</head>
{{-- Standalone layout: no database access, so it renders even when the database is unavailable. --}}
<body class="login-page">
<main class="panel login-panel" id="main">
    <a class="serif" href="{{ url('/') }}">THE NAIJA MIRROR.</a>
    @yield('content')
    <button type="button" data-theme-toggle aria-live="polite">Theme: system</button>
</main>
</body>
</html>
