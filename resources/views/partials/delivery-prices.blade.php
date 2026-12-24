{{-- The owner's delivery prices for these products, in each currency on the page. $with = the products' own cost by
     currency: then the whole total is shown too. --}}
@php($shop = \App\Support\Shop::class)
@php($money = \App\Support\Money::class)
@foreach($currencies as $code)
    @foreach([$shop::HOME => ['Delivery in Nigeria', 'Total in Nigeria'], $shop::ABROAD => ['Delivery to other countries', 'Total to other countries']] as $zone => [$label, $total])
        @php($feeIn = $shop::chargeCurrency($code, $products, $zone))
        @if($feeIn !== null)
        @php($fee = (int) $shop::deliveryFee($zone, $feeIn))
        <div data-price-in="{{ $code }}" data-zone="{{ $zone }}"><dt>{{ $label }}</dt><dd>{{ $fee === 0 ? 'Free' : $money::label($fee, $feeIn) }}</dd></div>
        @isset($with)<div class="order-total" data-price-in="{{ $code }}" data-zone="{{ $zone }}"><dt>{{ $total }}@if($feeIn !== $code)<span class="total-in">charged in {{ $shop::currencyName($feeIn) }}</span>@endif</dt><dd>{{ $money::label($with($feeIn) + $fee, $feeIn) }}</dd></div>@endisset
        @endif
    @endforeach
@endforeach
