@extends('layouts.public')
@php($summary = 'Digital products, T-shirts and songs from The Naija Mirror.')
@section('title', ($type ? $type->label().' | Shop' : 'Shop').' | '.config('app.name'))
@section('description', $summary)
@section('canonical', route('shop'))
@section('robots', \App\Support\Robots::for($any && ! $finder->isNarrowed()))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('CollectionPage', route('shop'), 'Shop', $summary, [['name' => 'Home', 'item' => route('home')], ['name' => 'Shop', 'item' => route('shop')]])])@endsection
@section('content')
<header class="room-title"><h1>Shop</h1></header>
@if(session('partner') === 'affiliate')<p class="notice" role="status">You came through the link of one of our partners. They may earn from what you buy. You pay the same.</p>
@elseif(session('partner') === 'friend')<p class="notice" role="status">You came through the link of a friend. They may get points when you buy.</p>@endif
<p class="shop-cart-link"><a href="{{ route('shop.cart') }}">Your cart<span data-cart-shown></span></a></p>
@if($front && $front['banner'])
    <section class="shop-banner" aria-labelledby="shop-banner-title"><h2 id="shop-banner-title">{{ $front['banner']['title'] }}</h2>@if($front['banner']['text'])<p>{{ $front['banner']['text'] }}</p>@endif
        @if($front['banner']['url'])<a class="button" href="{{ $front['banner']['url'] }}">Have a look</a>@endif</section>
@endif
@if($types->count() > 1)
    <nav class="shop-kinds" aria-label="Kinds of product">
        <a href="{{ route('shop') }}" @if($type === null) aria-current="page" @endif>Everything</a>
        @foreach($types as $kind)<a href="{{ route('shop', ['type' => $kind->value]) }}" @if($type === $kind) aria-current="page" @endif>{{ $kind->label() }}</a>@endforeach
    </nav>
@endif
@if(! $finder->isNarrowed() && $collections->isNotEmpty())
    <nav class="shop-kinds" aria-label="Collections">@foreach($collections as $c)<a href="{{ $c->url() }}">{{ $c->name }}</a>@endforeach</nav>
@endif
@if($any)@include('shop.find')@endif
@if($products->isNotEmpty() || $others->isNotEmpty())
    @if($finder->isNarrowed())<p class="shop-count" role="status">{{ $products->isEmpty() ? 'Nothing in the shop fits what you asked for.' : $products->count().' '.\Illuminate\Support\Str::plural('product', $products->count()) }} <a href="{{ route('shop') }}">Show everything</a>@isset($asked['in'])<br><small>Prices compared in {{ \App\Support\Money::WORLD[$asked['in']] }}.</small>@endisset</p>@endif
    @if($others->isNotEmpty())<h2>Other products</h2>@endif
    <div class="price-choice">
        @include('partials.currency-choice', ['name' => 'shown-currency', 'shown' => $asked['in'] ?? null])
        @php($rows = $front ? array_filter(['Featured' => $front['featured'], 'New arrivals' => $front['arrivals'], 'Bestsellers' => $front['best']], fn ($row) => $row->isNotEmpty()) : [])
        @foreach($rows as $title => $row)
            <section class="shop-row" aria-label="{{ $title }}"><h2>{{ $title }}</h2>
                <div class="product-grid">@foreach($row as $product)@include('partials.product-card', ['level' => 3])@endforeach</div></section>
        @endforeach
        {{-- Featured products stand above, so they are not repeated here. --}}
        @php($list = $products->isEmpty() ? $others : ($front ? $products->diff($front['featured']) : $products))
        @if($rows && $list->isNotEmpty())<h2>More products</h2>@endif
        <div class="product-grid">@foreach($list as $product)@include('partials.product-card', ['level' => $rows || $products->isEmpty() ? 3 : 2])@endforeach</div>
    </div>
@else
    <p class="room-empty">The shop opens with its first product.</p>
@endif
@include('partials.shop-questions')
@if(\App\Support\ShopSwitch::Help->isOn())<p class="shop-help-link"><a href="{{ route('shop.help') }}">Help with orders, delivery and returns</a></p>@endif
@endsection
