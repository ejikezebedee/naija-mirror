@extends('layouts.public')
@php($summary = 'Digital products, T-shirts and songs from The Naija Mirror.')
@section('title', ($type ? $type->label().' | Shop' : 'Shop').' | '.config('app.name'))
@section('description', $summary)
@section('canonical', route('shop'))
@section('robots', \App\Support\Robots::for($any && $type === null))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('CollectionPage', route('shop'), 'Shop', $summary, [['name' => 'Home', 'item' => route('home')], ['name' => 'Shop', 'item' => route('shop')]])])@endsection
@section('content')
<header class="room-title"><h1>Shop</h1></header>
<p class="shop-cart-link"><a href="{{ route('shop.cart') }}">Your cart<span data-cart-shown></span></a></p>
@if($types->count() > 1)
    <nav class="shop-kinds" aria-label="Kinds of product">
        <a href="{{ route('shop') }}" @if($type === null) aria-current="page" @endif>Everything</a>
        @foreach($types as $kind)<a href="{{ route('shop', ['type' => $kind->value]) }}" @if($type === $kind) aria-current="page" @endif>{{ $kind->label() }}</a>@endforeach
    </nav>
@endif
@if($type === null && $collections->isNotEmpty())
    <nav class="shop-kinds" aria-label="Collections">@foreach($collections as $c)<a href="{{ $c->url() }}">{{ $c->name }}</a>@endforeach</nav>
@endif
@if($products->isNotEmpty())
    <div class="price-choice">
        @include('partials.currency-choice', ['name' => 'shown-currency'])
        <div class="product-grid">@foreach($products as $product)@include('partials.product-card', ['level' => 2])@endforeach</div>
    </div>
@else
    <p class="room-empty">{{ $any ? 'Nothing of this kind yet.' : 'The shop opens with its first product.' }}</p>
@endif
@endsection
