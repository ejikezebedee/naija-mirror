@extends('layouts.public')
@section('title', 'Compare products | Shop | '.config('app.name'))
@section('description', 'Products of The Naija Mirror shop side by side.')
@section('canonical', route('shop.compare'))
@section('robots', 'noindex,follow')
@section('content')
@php($quick = \App\Support\ShopSwitch::Quick->isOn())
@include('partials.shop-head')
@php($with = fn (array $slugs) => route('shop.compare', ['p' => array_values($slugs)]))
@php($slugs = $chosen->pluck('slug')->all())
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / Compare</nav>
<header class="room-title"><h1>Compare products</h1></header>
@if($chosen->isEmpty())<p>Choose the first product.</p>@elseif($chosen->count() === 1)<p>Choose another one to see them side by side.</p>@endif
@if($more->isNotEmpty())
<form class="compare-add" method="get" action="{{ route('shop.compare') }}">
    @foreach($slugs as $slug)<input type="hidden" name="p[]" value="{{ $slug }}">@endforeach
    <label for="compare-with">Product</label>
    <select id="compare-with" name="p[]" required><option value="">Choose</option>@foreach($more as $one)<option value="{{ $one->slug }}" translate="no">{{ $one->name }}</option>@endforeach</select>
    <button class="button">Add</button>
</form>
@endif
@if($chosen->isNotEmpty())
<div class="price-choice">
@include('partials.currency-choice', ['name' => 'shown-currency'])
<div class="compare-scroll" tabindex="0" role="region" aria-label="Compare products"><table class="compare">
    <thead><tr><td></td>@foreach($chosen as $product)<th scope="col">
        <a href="{{ $product->url() }}">@if($product->media?->isPublic())<img src="{{ $product->media->url(480) }}" width="160" height="160" alt="">@else<span class="product-blank"></span>@endif<span translate="no">{{ $product->name }}</span></a>
        <a class="compare-out" href="{{ $with(array_diff($slugs, [$product->slug])) }}">Take away<span class="sr-only" translate="no">: {{ $product->name }}</span></a></th>@endforeach</tr></thead>
    <tbody>
        <tr><th scope="row">Price</th>@foreach($chosen as $product)<td><span class="product-price">@include('partials.product-price')</span></td>@endforeach</tr>
        <tr><th scope="row">Now</th>@foreach($chosen as $product)<td>{{ [\App\Models\Product::SOLD_OUT => 'Sold out', \App\Models\Product::SOON => 'Available soon'][$product->stateShown()] ?? 'You can buy it' }}</td>@endforeach</tr>
        @if(array_intersect_key($stars, $chosen->keyBy('id')->all()) !== [])<tr><th scope="row">Reviews</th>@foreach($chosen as $product)<td>@isset($stars[$product->id]){{ $stars[$product->id]['average'] }} out of 5 @else<span class="muted">None yet</span>@endisset</td>@endforeach</tr>@endif
        @if($chosen->contains(fn ($p) => $p->options))<tr><th scope="row">Size</th>@foreach($chosen as $product)<td>{{ collect(array_keys($product->options ?? []))->filter(fn ($s) => $product->leftOf((string) $s) !== 0 || $product->comesLater((string) $s))->join(', ') ?: '–' }}</td>@endforeach</tr>@endif
        @if($chosen->contains(fn ($p) => $p->colour))<tr><th scope="row">Colour</th>@foreach($chosen as $product)<td>{{ $product->colour ?? '–' }}</td>@endforeach</tr>@endif
        @foreach(\App\Models\Product::SPECS as $key => $label)@if($chosen->contains(fn ($p) => isset($p->specs[$key])))<tr><th scope="row">{{ $label }}</th>@foreach($chosen as $product)<td>{{ $product->specs[$key] ?? '–' }}</td>@endforeach</tr>@endif @endforeach
    </tbody>
</table></div></div>
@endif
@endsection
