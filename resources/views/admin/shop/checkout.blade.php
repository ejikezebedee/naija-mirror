@extends('layouts.admin')
@section('title', 'Checkout')
@section('content')
@php($get = fn (string $key) => \App\Models\Setting::get('shop.'.$key) ?? [])
@php($zones = [\App\Support\Shop::HOME => 'In Nigeria', \App\Support\Shop::ABROAD => 'Other countries'])
@php($methods = array_values(old('methods', $get('methods'))))
@php($taxes = array_values(old('tax', collect($get('tax'))->map(fn ($rate, $country) => ['country' => $country, 'rate' => $rate / 100])->values()->all())))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Checkout</h1><p>Everything here is optional. What you leave empty is not offered. The usual delivery prices are on the <a href="{{ route('admin.shop') }}">Shop page</a>.</p></div></div>
@include('admin.shop.checkout-links')
<form method="post" action="{{ route('admin.shop.checkout.update') }}">@csrf @method('PUT')
<section class="panel"><h2>Usual delivery</h2>
    @foreach($zones as $zone => $label)
    <label>{{ $label }}: how long it takes, in your words<input name="standard[{{ $zone }}]" maxlength="120" value="{{ old("standard.$zone", $get('standard')[$zone] ?? '') }}"></label>
    <fieldset class="price-boxes"><legend>{{ $label }}: free when the products cost this or more</legend>@include('admin.shop.money-boxes', ['name' => "free_from[$zone]", 'at' => "free_from.$zone", 'prices' => $get('free_from')[$zone] ?? []])</fieldset>
    @endforeach
    <p class="muted">The price of the products counts, before any discount.</p>
</section>
<section class="panel"><h2>Other ways to deliver</h2>
    <p class="muted">For example a faster courier. Buyers choose between them and the usual delivery. Fill in the same currencies as for the usual delivery, or it is not offered. To remove one, empty its name.</p>
    @for($i = 0; $i < min(8, count($methods) + 1); $i++)
    @php($m = $methods[$i] ?? [])
    <fieldset class="stock-size"><legend>{{ $m['name'] ?? 'A new way' }}</legend><input type="hidden" name="methods[{{ $i }}][id]" value="{{ $m['id'] ?? '' }}">
        <div class="field-pair"><label>Name<input name="methods[{{ $i }}][name]" maxlength="80" value="{{ $m['name'] ?? '' }}"></label>
        <label>Where<select name="methods[{{ $i }}][zone]">@foreach($zones as $zone => $label)<option value="{{ $zone }}" @selected(($m['zone'] ?? '') === $zone)>{{ $label }}</option>@endforeach</select></label>
        <label>How long it takes, in your words<input name="methods[{{ $i }}][days]" maxlength="120" value="{{ $m['days'] ?? '' }}"></label></div>
        <div class="price-boxes">@foreach(\App\Support\Money::WORLD as $code => $currency)@php($kept = $m['prices'][$code] ?? null)<label>{{ $currency }} ({{ \App\Support\Money::CURRENCIES[$code] }})<input type="text" inputmode="decimal" name="methods[{{ $i }}][prices][{{ $code }}]" maxlength="20" autocomplete="off" value="{{ is_int($kept) ? number_format($kept / 100, 2, '.', '') : $kept }}"></label>@endforeach</div>
    </fieldset>
    @endfor
</section>
<section class="panel"><h2>Orders</h2>
    <fieldset class="price-boxes"><legend>Smallest order, without delivery (free things are never stopped)</legend>@include('admin.shop.money-boxes', ['name' => 'minimum', 'at' => 'minimum', 'prices' => $get('minimum')])</fieldset>
    <fieldset class="price-boxes"><legend>Gift wrapping (0 = free; empty = you do not wrap)</legend>@include('admin.shop.money-boxes', ['name' => 'wrap', 'at' => 'wrap', 'prices' => $get('wrap')])</fieldset>
    <label>What buyers in other countries read about customs and import tax<textarea name="customs" rows="3" maxlength="1000">{{ old('customs', \App\Support\Shop::customs()) }}</textarea></label>
</section>
<section class="panel"><h2>Tax</h2>
    <p>Your prices stay the same. The site only shows how much tax is inside them, for the country of the buyer. Ask your tax adviser which countries and rates apply to you. Without a rate, nothing is said about tax.</p>
    @for($i = 0; $i < count($taxes) + 2; $i++)
    @php($t = $taxes[$i] ?? [])
    <div class="field-pair"><label>Country<select name="tax[{{ $i }}][country]"><option value="">None</option>@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(($t['country'] ?? '') === $code)>{{ $country }}</option>@endforeach</select></label>
    <label>Rate in percent<input name="tax[{{ $i }}][rate]" inputmode="decimal" maxlength="6" value="{{ $t['rate'] ?? '' }}"></label></div>
    @endfor
</section>
<button class="primary">Save</button>
</form>
@endsection
