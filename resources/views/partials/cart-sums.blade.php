{{-- What this cart costs in one currency, worked out by App\Services\Shop\Totals.
     $code = the currency the buyer chose, $zones = the quote for each part of the world we deliver to, or only '' when nothing is sent,
     $about = the same parcel abroad in dollars or euros while only naira can be charged, or null. --}}
@php([$money, $shop] = [\App\Support\Money::class, \App\Support\Shop::class])
{{-- Said once when it is the same wherever it goes; otherwise for each part of the world. --}}
@php($same = collect($zones)->map(fn ($q) => [$q->currency, $q->discountIds(), $q->off, $q->wrap, $q->problem, $q->smallest, $q->hint, $q->points])->unique()->count() === 1)
@foreach($zones as $zone => $q)
@php($at = $zone === '' || $same ? '' : ' data-zone='.$zone)
@if(! $same || $loop->first)
@if($q->off > 0)<div data-price-in="{{ $code }}"{{ $at }}><dt>{{ $q->offLabel() }}@if($q->has('first_order'))<span class="total-in">Only on a first order</span>@elseif($q->has('once'))<span class="total-in">Once for each email address</span>@endif</dt><dd>−{{ $money::label($q->off, $q->currency) }}</dd></div>@endif
@if($q->points > 0)<div data-price-in="{{ $code }}"{{ $at }}><dt>{{ number_format($q->points) }} of your points</dt><dd>−{{ $money::label($q->pointsOff, $q->currency) }}</dd></div>@endif
@if($q->hint)<div data-price-in="{{ $code }}"{{ $at }}><dt>{{ $q->hint }}</dt><dd></dd></div>@endif
@if($q->problem)<div class="cart-problem" data-price-in="{{ $code }}"{{ $at }}><dt>{{ $q->problem }}</dt><dd></dd></div>@endif
@if($q->wrap !== null)<div data-price-in="{{ $code }}"{{ $at }}><dt>Gift wrapping</dt><dd>{{ $q->wrap === 0 ? 'Free' : $money::label($q->wrap, $q->currency) }}</dd></div>@endif
@if($q->smallest)<div class="cart-problem" data-price-in="{{ $code }}"{{ $at }}><dt>The smallest order is {{ $money::label($q->smallest, $q->currency) }}, without delivery.</dt><dd></dd></div>@endif
@endif
@endforeach
@foreach($zones as $zone => $q)
@php($read = $zone !== '' && $shop::isAbroad($zone) ? $about : null)
@php($collected = str_starts_with((string) $q->method, 'Collect it: '))
@if($zone !== '')
<div data-price-in="{{ $code }}" data-zone="{{ $zone }}"><dt>{{ $collected ? $q->method : $shop::placeLabel($zone).($q->method ? ', '.$q->method : '') }}@if($q->days)<span class="total-in">{{ $q->days }}</span>@endif @if($q->freeFrom)<span class="total-in">{{ \Illuminate\Support\Str::replaceStart('Delivery', 'Free delivery', $shop::placeLabel($zone)) }} from {{ $money::label($q->freeFrom, $q->currency) }}</span>@endif @if($q->deliveryLabel())<span class="total-in">{{ $q->deliveryLabel() }}</span>@endif @if($read && $q->delivery > 0)<span class="total-in">charged as {{ $money::label($q->delivery, $q->currency) }} in {{ $shop::currencyName($q->currency) }}</span>@endif</dt><dd>{{ $q->delivery === 0 ? 'Free' : ($read ? 'About '.$money::label($read->delivery, $read->currency) : $money::label($q->delivery, $q->currency)) }}</dd></div>
@endif
@if($zone !== '' || $q->off > 0 || $q->points > 0)<div class="order-total" data-price-in="{{ $code }}"@if($zone !== '') data-zone="{{ $zone }}"@endif><dt>{{ $zone === '' ? 'Total' : $shop::placeLabel($zone, true) }}@if($read && $q->total() > 0)<span class="total-in">charged as {{ $money::label($q->total(), $q->currency) }} in {{ $shop::currencyName($q->currency) }}</span>@elseif($q->currency !== $code)<span class="total-in">charged in {{ $shop::currencyName($q->currency) }}</span>@endif</dt><dd>{{ $q->total() === 0 ? 'Free' : ($read ? 'About '.$money::label($read->total(), $read->currency) : $money::label($q->total(), $q->currency)) }}</dd></div>@endif
@endforeach
