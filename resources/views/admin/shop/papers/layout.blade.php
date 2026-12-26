<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>@yield('title') {{ isset($order) ? $order->number() : '' }}</title>
<link rel="stylesheet" href="{{ asset('assets/parcel.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/print.js') }}?v={{ $assetVersion }}" defer></script>
</head>
<body>
<p class="screen">@isset($order)<a href="{{ route('admin.shop.order', $order) }}">Back to the order</a>@else<a href="{{ route('admin.shop.orders', ['show' => 'to-send']) }}">Back to the orders</a>@endisset <button type="button" data-print hidden>Print this page</button> <span>You can also print it with your browser. Only the paper below is printed.</span></p>
<main class="paper @yield('kind')">@yield('paper')</main>
</body>
</html>
