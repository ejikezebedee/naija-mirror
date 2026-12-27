@extends('layouts.public')
@php($summary = $collection->slogan ?? $collection->name.' from The Naija Mirror shop.')
@section('title-keep', '1')
@section('title', $collection->name.' | Shop | '.config('app.name'))
@section('description', $summary)
@section('canonical', $collection->url())
@section('robots', \App\Support\Robots::for(true))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('CollectionPage', $collection->url(), $collection->name, $summary, [['name' => 'Home', 'item' => route('home')], ['name' => 'Shop', 'item' => route('shop')], ['name' => $collection->name, 'item' => $collection->url()]])])@endsection
@section('content')
@php($quick = \App\Support\ShopSwitch::Quick->isOn())
@include('partials.shop-head')
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / <span translate="no">{{ $collection->name }}</span></nav>
<header class="room-title"><h1 translate="no">{{ $collection->name }}</h1>@if($collection->slogan)<p>{{ $collection->slogan }}</p>@endif</header>
<p class="shop-cart-link"><a href="{{ route('shop.cart') }}"@if($quick) data-drawer="{{ route('shop.cart.drawer') }}" @endif>Your cart<span data-cart-shown></span></a></p>
@include('partials.shop-blocks')
<div class="price-choice">
    @include('partials.currency-choice', ['name' => 'shown-currency'])
    <div class="product-grid">@foreach($products as $product)@include('partials.product-card', ['level' => 2, 'atOnce' => $loop->index < 2 && ! $blocks->contains(fn ($b) => isset($b['found']))])@endforeach</div>
</div>
@endsection
