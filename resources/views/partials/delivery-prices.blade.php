{{-- The owner's delivery prices for these products, in each currency on the page. The cart adds up in cart-sums. --}}
@php($shop = \App\Support\Shop::class)
@php($money = \App\Support\Money::class)
@php($grams = \App\Services\Shop\Shipping\Load::grams(array_map(fn ($p) => ['product' => $p, 'quantity' => 1], $products)))
@foreach($currencies as $code)
    @foreach($shop::zones() as $zone)
        @php([$label, $usualPlace] = [$shop::placeLabel($zone), $shop::isUsual($zone)])
        @php($label = isset(\App\Services\Shop\Shipping\Zones::points()[$zone]) ? 'Collect it: '.\App\Services\Shop\Shipping\Zones::name($zone) : $label)
        @php($feeIn = $shop::chargeCurrency($code, $products, $zone, $grams))
        @if($feeIn !== null)
        @php($priceIn = fn ($c) => $shop::usualFee($zone, $feeIn, $c, $products, $grams))
        @php($fee = (int) $priceIn($feeIn))
        {{-- Abroad the price is read in euros or dollars, never in naira when the owner gave one of them. --}}
        @php($shown = collect($shop::isAbroad($zone) ? [$code, 'USD', 'EUR'] : [])->first(fn ($c) => $c !== 'NGN' && $priceIn($c) !== null) ?? $feeIn)
        <div data-price-in="{{ $code }}" data-zone="{{ $zone }}"><dt>{{ $label }}@if($usualPlace && $shop::standardDays($zone))<span class="total-in">{{ $shop::standardDays($zone) }}</span>@endif @if($shown !== $feeIn)<span class="total-in">charged as {{ $fee === 0 ? 'free' : $money::label($fee, $feeIn) }} in {{ $shop::currencyName($feeIn) }}</span>@endif</dt><dd>{{ $priceIn($shown) === 0 ? 'Free' : $money::label((int) $priceIn($shown), $shown) }}</dd></div>
        @endif
    @endforeach
@endforeach
