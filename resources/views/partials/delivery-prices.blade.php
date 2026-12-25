{{-- The owner's delivery prices for these products, in each currency on the page. The cart adds up in cart-sums. --}}
@php($shop = \App\Support\Shop::class)
@php($money = \App\Support\Money::class)
@foreach($currencies as $code)
    @foreach([$shop::HOME => 'Delivery in Nigeria', $shop::ABROAD => 'Delivery to other countries'] as $zone => $label)
        @php($feeIn = $shop::chargeCurrency($code, $products, $zone))
        @if($feeIn !== null)
        @php($fee = (int) $shop::deliveryFee($zone, $feeIn))
        {{-- Abroad the price is read in euros or dollars, never in naira when the owner gave one of them. --}}
        @php($shown = collect($zone === $shop::ABROAD ? [$code, 'USD', 'EUR'] : [])->first(fn ($c) => $c !== 'NGN' && $shop::deliveryFee($zone, $c) !== null) ?? $feeIn)
        <div data-price-in="{{ $code }}" data-zone="{{ $zone }}"><dt>{{ $label }}@if($shop::standardDays($zone))<span class="total-in">{{ $shop::standardDays($zone) }}</span>@endif @if($shown !== $feeIn)<span class="total-in">charged as {{ $fee === 0 ? 'free' : $money::label($fee, $feeIn) }} in {{ $shop::currencyName($feeIn) }}</span>@endif</dt><dd>{{ $shop::deliveryFee($zone, $shown) === 0 ? 'Free' : $money::label((int) $shop::deliveryFee($zone, $shown), $shown) }}</dd></div>
        @endif
    @endforeach
@endforeach
