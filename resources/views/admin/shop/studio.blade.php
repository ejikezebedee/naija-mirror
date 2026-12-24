@extends('layouts.admin')
@section('title', 'Design studio: '.$product->name)
@section('content')
@php($prices = $product->prices())
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.edit', $product) }}">{{ $product->name }}</a></div><h1>Design studio</h1></div>@if($product->published && $product->hasStudio())<a href="{{ route('shop.design', $product->slug) }}">Open the studio</a>@endif</div>
<div class="panel">
    <p>Here customers put their own text and pictures on this T-shirt. Ask your printer for the numbers below. The studio opens once you save them, and only for the sides you fill in.</p>
    <p class="muted">Sizes are in millimetres: 300 is 30 cm. Leave every side empty to close the studio.</p>
</div>
<form class="panel" method="post" action="{{ route('admin.shop.studio', $product) }}" data-once>
    @csrf @method('PUT')
    @foreach(\App\Services\Studio\DesignContent::SIDES as $side => $label)
    <fieldset class="price-boxes"><legend>{{ $label }}</legend>
        @foreach(['w' => 'Print width (mm)', 'h' => 'Print height (mm)', 'safe' => 'Safe edge (mm)'] as $key => $name)<label>{{ $name }}<input inputmode="decimal" autocomplete="off" maxlength="8" name="areas[{{ $side }}][{{ $key }}]" value="{{ old("areas.$side.$key", $studio['areas'][$side][$key] ?? '') }}">@error("areas.$side.$key")<span class="error">{{ $message }}</span>@enderror</label>@endforeach
    </fieldset>
    @endforeach
    <p class="muted">Safe edge: how far text should stay away from the edge of the print.</p>
    <fieldset class="price-boxes"><legend>The least your printer accepts</legend>
        @foreach(['min_dpi' => 'Picture sharpness (dots per inch, DPI)', 'min_text' => 'Text size (mm)', 'min_line' => 'Line thickness (mm)'] as $key => $name)<label>{{ $name }}<input inputmode="decimal" autocomplete="off" maxlength="8" name="{{ $key }}" value="{{ old($key, $studio[$key] ?? '') }}">@error($key)<span class="error">{{ $message }}</span>@enderror</label>@endforeach
    </fieldset>
    <label>Colour of the T-shirt, so customers see their design on it<input type="color" name="shirt" value="{{ old('shirt', $studio['shirt'] ?? '#ffffff') }}"></label>
    <fieldset class="price-boxes"><legend>Your extra price for each printed side</legend>
        @foreach(\App\Support\Money::WORLD as $code => $name)<label>{{ $name }} ({{ \App\Support\Money::CURRENCIES[$code] }})<input inputmode="decimal" autocomplete="off" maxlength="20" name="extra[{{ $code }}]" value="{{ old('extra.'.$code, isset($studio['extra'][$code]) ? number_format($studio['extra'][$code] / 100, 2, '.', '') : '') }}">@error('extra.'.$code)<span class="error">{{ $message }}</span>@enderror</label>@endforeach
    </fieldset>
    <p class="muted">It is added to the price of the T-shirt. You choose it; 0 means no extra. In a currency you leave empty, nobody can buy an own design.@if($prices) This T-shirt costs {{ implode(', ', array_map(fn ($c) => \App\Support\Money::label($prices[$c], $c), array_keys($prices))) }}.@endif</p>
    <button class="primary">Save</button>
</form>
@endsection
