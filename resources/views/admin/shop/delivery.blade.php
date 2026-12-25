@extends('layouts.admin')
@section('title', 'Delivery')
@section('content')
@php([$money, $load, $states] = [\App\Support\Money::class, \App\Services\Shop\Shipping\Load::class, \App\Services\Shop\Shipping\States::ALL])
@php($get = fn (string $key) => \App\Models\Setting::get('shop.'.$key) ?? [])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Delivery</h1><p>Everything here is optional. A place you do not name keeps the usual prices of the <a href="{{ route('admin.shop') }}">Shop page</a>.</p></div></div>
@include('admin.shop.checkout-links')
<section class="panel"><h2>Places with their own price</h2>
    @unless(\App\Support\ShopSwitch::Zones->isOn())<p class="notice">“{{ \App\Support\ShopSwitch::Zones->label() }}” is switched off on the Shop page, so these do not count now.</p>@endunless
    @if($zones === [])<p>None yet. For example one zone for Lagos, one for West Africa. You can also close a place, so nobody there can order a parcel.</p>@endif
    <ul class="plain-list">
    @foreach($zones as $zone)
        <li><a href="{{ route('admin.shop.delivery.zone', $zone['id']) }}">{{ $zone['name'] }}</a>: {{ collect($zone['countries'])->map(fn ($c) => $countries[$c] ?? $c)->merge(collect($zone['states'])->map(fn ($s) => $states[$s] ?? $s))->join(', ') }}.
            @if($zone['blocked'])<strong>We do not deliver there.</strong>@elseif($zone['methods'] === [])<span class="muted">No price yet: the usual prices count.</span>@else
            @foreach($zone['methods'] as $m)<br>{{ $m['name'] }}: @foreach($m['steps'] as $s){{ $s['up_to'] === null ? (count($m['steps']) === 1 ? 'any weight' : 'heavier') : 'up to '.$load::kilos($s['up_to']).' kg' }} {{ collect($s['prices'])->map(fn ($p, $c) => $p === 0 ? 'free ('.$c.')' : $money::label($p, $c))->join(' / ') }}@if(! $loop->last), @endif @endforeach @endforeach @endif</li>
    @endforeach
    </ul>
    <a class="button" href="{{ route('admin.shop.delivery.zone.new') }}">A new zone</a>
</section>
@if($unweighed->isNotEmpty())
<section class="panel"><h2>Without a weight</h2>
    <p>These have no weight yet. Where your price depends on the weight, buyers cannot order them until you write it down.</p>
    <ul class="plain-list">@foreach($unweighed as $p)<li><a href="{{ $ready ? route('admin.shop.parcel.product', $p) : route('admin.shop.edit', $p) }}">{{ $p->name }}</a></li>@endforeach</ul>
</section>
@endif
@if($ready)
@php([$points, $own] = [array_values(old('pickups', $get('pickups'))), array_values(old('carriers', $get('carriers')))])
<form method="post" action="{{ route('admin.shop.delivery.update') }}">@csrf @method('PUT')
<section class="panel"><h2>Places to collect</h2>
    <p class="muted">Buyers can choose to collect their order there. Write a price in each currency, 0 = free; empty = not offered. To remove a place, empty its name.</p>
    @for($i = 0; $i < min(20, count($points) + 1); $i++)
    @php($p = $points[$i] ?? [])
    <fieldset class="stock-size"><legend>{{ $p['name'] ?? 'A new place' }}</legend><input type="hidden" name="pickups[{{ $i }}][id]" value="{{ $p['id'] ?? '' }}">
        <div class="field-pair"><label>Name<input name="pickups[{{ $i }}][name]" maxlength="60" value="{{ $p['name'] ?? '' }}"></label>
        <label>Country<select name="pickups[{{ $i }}][country]">@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(($p['country'] ?? '') === $code)>{{ $country }}</option>@endforeach</select></label></div>
        <label>Address<textarea name="pickups[{{ $i }}][address]" rows="3" maxlength="300">{{ $p['address'] ?? '' }}</textarea></label>
        <label>When it is open, in your words (optional)<textarea name="pickups[{{ $i }}][hours]" rows="2" maxlength="200">{{ $p['hours'] ?? '' }}</textarea></label>
        <div class="price-boxes">@include('admin.shop.money-boxes', ['name' => "pickups[$i][prices]", 'at' => "pickups.$i.prices", 'prices' => array_filter($p['prices'] ?? [], 'is_int')])</div>
    </fieldset>
    @endfor
</section>
<section class="panel"><h2>Who carries your parcels</h2>
    <p>You bring the parcel to the carrier and type the tracking number on the order. If you add the carrier’s tracking address here, buyers get a link. Open a parcel on the carrier’s website, copy the address, and write <strong>{number}</strong> where the tracking number stands. To remove a carrier, empty its name.</p>
    @for($i = 0; $i < min(20, count($own) + 1); $i++)
    <div class="field-pair"><input type="hidden" name="carriers[{{ $i }}][id]" value="{{ $own[$i]['id'] ?? '' }}"><label>Name of the carrier<input name="carriers[{{ $i }}][name]" maxlength="80" value="{{ $own[$i]['name'] ?? '' }}"></label>
    <label>Its tracking address (optional)<input name="carriers[{{ $i }}][pattern]" maxlength="300" autocomplete="off" spellcheck="false" value="{{ $own[$i]['pattern'] ?? '' }}"></label></div>
    @endfor
    <details><summary>Carriers that could be connected</summary><ul class="plain-list">@foreach($carriers as $carrier)<li><strong>{{ $carrier->name() }}.</strong> {{ $carrier->needs() }}</li>@endforeach</ul></details>
</section>
<section class="panel"><h2>On the papers</h2>
    <label>Your address, for labels and returns<textarea name="sender" rows="4" maxlength="300">{{ old('sender', $get('sender') ?: '') }}</textarea></label>
    <label>Large light parcels: the number your carrier divides by (optional)<input name="volume_divisor" inputmode="numeric" maxlength="5" value="{{ old('volume_divisor', $get('volume_divisor') ?: '') }}"></label>
    <p class="muted">Some carriers charge a large light parcel as if it were heavier: length × width × height in centimetres, divided by their number, is the weight in kilograms. Ask your carrier. Empty: only the real weight counts.</p>
</section>
<button class="primary">Save</button>
</form>
@endif
@endsection
