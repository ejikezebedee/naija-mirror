<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Return label {{ $return->number }}</title>
<link rel="stylesheet" href="{{ asset('assets/parcel.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/print.js') }}?v={{ $assetVersion }}" defer></script>
</head>
<body>
<p class="screen"><a href="{{ $back }}">Back</a> <button type="button" data-print hidden>Print this page</button> <span>You can also print it with your browser. Only the paper below is printed.</span></p>
<main class="paper label">
<h1 class="screen-only">Return label</h1>
@if($order->delivery)<p class="from">From<br><span class="address">{{ collect([$order->delivery['name'], $order->delivery['street'], trim($order->delivery['postcode'].' '.$order->delivery['city']), $order->delivery['region'], \Locale::getDisplayRegion('-'.$order->delivery['country'], 'en')])->filter()->join("\n") }}</span></p>@endif
<p class="to">To</p>
<p class="address big">{{ $to }}</p>
<p class="big">{{ $return->number }}</p>
<p class="small">Return of order {{ $order->number() }}</p>
<p class="screen-only">This is only an address label. It pays no postage.</p>
</main>
</body>
</html>
