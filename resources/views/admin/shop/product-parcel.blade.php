@extends('layouts.admin')
@section('title', 'Parcel and customs: '.$product->name)
@section('content')
@php($cm = fn (?int $mm) => $mm === null ? '' : rtrim(rtrim(number_format($mm / 10, 1, '.', ''), '0'), '.'))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.edit', $product) }}">{{ $product->name }}</a></div><h1>Parcel and customs</h1><p>For one piece, packed. Everything is optional.</p></div></div>
<form class="panel" method="post" action="{{ route('admin.shop.parcel.product.update', $product) }}">@csrf @method('PUT')
    <h2>Weight and size</h2>
    <fieldset class="price-boxes"><legend>For delivery prices by weight</legend>
        @foreach(['weight' => ['Weight (kg)', \App\Services\Shop\Shipping\Load::kilos($parcel->weight_grams)], 'length' => ['Length (cm)', $cm($parcel->length_mm)], 'width' => ['Width (cm)', $cm($parcel->width_mm)], 'height' => ['Height (cm)', $cm($parcel->height_mm)]] as $key => [$name, $value])<label>{{ $name }}<input inputmode="decimal" autocomplete="off" maxlength="9" name="{{ $key }}" value="{{ old($key, $value) }}">@error($key)<span class="error">{{ $message }}</span>@enderror</label>@endforeach
    </fieldset>
    <h2>For customs</h2>
    <p class="muted">Printed on the customs paper of a parcel to another country, and only what you fill in here. Ask your carrier or customs which HS code is right: the site does not know it.</p>
    <label>What it is, for example what it is made of<input name="customs_name" maxlength="120" value="{{ old('customs_name', $parcel->customs_name) }}">@error('customs_name')<span class="error">{{ $message }}</span>@enderror</label>
    <div class="field-pair"><label>HS code<input name="hs_code" inputmode="decimal" autocomplete="off" maxlength="16" value="{{ old('hs_code', $parcel->hs_code) }}">@error('hs_code')<span class="error">{{ $message }}</span>@enderror</label>
    <label>Made in<select name="origin_country"><option value="">Not entered</option>@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(old('origin_country', $parcel->origin_country) === $code)>{{ $country }}</option>@endforeach</select></label></div>
    <fieldset class="price-boxes"><legend>Value of one piece for customs</legend>@include('admin.shop.money-boxes', ['name' => 'declared', 'at' => 'declared', 'prices' => $parcel->declared ?? []])</fieldset>
    <button class="primary">Save</button>
</form>
@endsection
