@use(App\Services\Shop\Finance\PaperPdf)
@use(App\Support\Money)
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>{{ $paper->label() }} {{ $c['number'] ?? $c['order'] }}</title>
<link rel="stylesheet" href="{{ asset('assets/parcel.css') }}?v={{ $assetVersion }}">
<script src="{{ asset('assets/print.js') }}?v={{ $assetVersion }}" defer></script>
</head>
<body>
<nav class="screen" aria-label="This paper"><a href="{{ $back }}">Back to the order</a> @if($pdf)<a href="{{ $pdf }}">Download as PDF</a> @endif<button type="button" data-print hidden>Print this page</button> <span>You can also print it with your browser{{ $pdf ? '' : ', or save it as a PDF there' }}.</span></nav>
<main class="paper">
    <p class="big">{{ config('app.name') }}</p>
    <h1>{{ $paper->label() }}</h1>
    <p>@foreach(PaperPdf::facts($c) as [$name, $value]){{ $name }}: <strong>{{ $value }}</strong><br>@endforeach</p>
    @if($c['number'] === null)<p>This is not an invoice.</p>@endif
    <div class="two">
        @if($c['seller'] !== [])<section><h2>Sold by</h2><p class="address">{{ implode("\n", PaperPdf::sellerLines($c['seller'])) }}</p></section>@endif
        <section><h2>For</h2><p class="address">{{ implode("\n", [...$c['buyer'], $c['email']]) }}</p></section>
    </div>
    <div class="sums" tabindex="0" role="group" aria-label="What was paid"><table class="money"><thead><tr><th scope="col">What</th><th scope="col">Pieces</th><th scope="col">Each</th><th scope="col">Total</th></tr></thead><tbody>
    @foreach($c['lines'] as [$name, $quantity, $unit, $total])<tr><td>{{ $name }}</td><td>{{ $quantity }}</td><td>{{ Money::label($unit, $c['currency']) }}</td><td>{{ Money::label($total, $c['currency']) }}</td></tr>@endforeach
    @foreach($c['extras'] as [$name, $minor])<tr><td colspan="3">{{ $name }}</td><td>{{ $minor === 0 ? 'Free' : Money::signed($minor, $c['currency']) }}</td></tr>@endforeach
    </tbody><tfoot>
    @foreach(PaperPdf::sums($c) as [$name, $minor])<tr><th scope="row" colspan="3">{{ $name }}</th><td>@if($loop->last)<strong>{{ Money::label($minor, $c['currency']) }}</strong>@else{{ Money::label($minor, $c['currency']) }}@endif</td></tr>@endforeach
    </tfoot></table></div>
    @foreach(array_filter([$c['note'], $c['seller']['footer'] ?? null]) as $text)<p class="address">{{ $text }}</p>@endforeach
</main>
</body>
</html>
