@extends('layouts.public')
@php($summary = 'Digital products, T-shirts and songs from The Naija Mirror.')
{{-- What was asked for is not for search engines. Every page of the whole list has an address of its own. --}}
@php($here = $first || $finder->isNarrowed() ? route('shop') : $list->url($list->currentPage()))
@section('title', ($type ? $type->label().' | Shop' : 'Shop').($first ? '' : ' · Page '.$list->currentPage()).' | '.config('app.name'))
@section('description', $summary)
@section('canonical', $here)
@section('robots', \App\Support\Robots::for($any && ! $finder->isNarrowed()))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('CollectionPage', $here, 'Shop', $summary, [['name' => 'Home', 'item' => route('home')], ['name' => 'Shop', 'item' => route('shop')]])])@endsection
@push('head')
    @if($list->previousPageUrl())<link rel="prev" href="{{ $list->previousPageUrl() }}">@endif
    @if($list->nextPageUrl())<link rel="next" href="{{ $list->nextPageUrl() }}">@endif
@endpush
@section('content')
@php($quick = \App\Support\ShopSwitch::Quick->isOn())
@include('partials.shop-head')
<header class="room-title"><h1>Shop</h1></header>
@if(session('partner') === 'affiliate')<p class="notice" role="status">You came through the link of one of our partners. They may earn from what you buy. You pay the same.</p>
@elseif(session('partner') === 'friend')<p class="notice" role="status">You came through the link of a friend. They may get points when you buy.</p>@endif
<p class="shop-cart-link"><a href="{{ route('shop.cart') }}"@if($quick) data-drawer="{{ route('shop.cart.drawer') }}" @endif>Your cart<span data-cart-shown></span></a></p>
@if($front && $front['banner'])
    <section class="shop-banner" aria-labelledby="shop-banner-title"><h2 id="shop-banner-title">{{ $front['banner']['title'] }}</h2>@if($front['banner']['text'])<p>{{ $front['banner']['text'] }}</p>@endif
        @if($front['banner']['url'])<a class="button" href="{{ $front['banner']['url'] }}">Have a look</a>@endif</section>
@endif
@include('partials.shop-blocks')
@if($types->count() > 1)
    <nav class="shop-kinds" aria-label="Kinds of product">
        <a href="{{ route('shop') }}" @if($type === null) aria-current="page" @endif>Everything</a>
        @foreach($types as $kind)<a href="{{ route('shop', ['type' => $kind->value]) }}" @if($type === $kind) aria-current="page" @endif>{{ $kind->label() }}</a>@endforeach
    </nav>
@endif
@if(! $finder->isNarrowed() && $collections->isNotEmpty())
    <nav class="shop-kinds" aria-label="Collections">@foreach($collections as $c)<a href="{{ $c->url() }}" translate="no">{{ $c->name }}</a>@endforeach</nav>
@endif
@if($pages->isNotEmpty())<nav class="shop-kinds" aria-label="More in the shop">@foreach($pages as $page)<a href="{{ $page['url'] }}">{{ $page['title'] }}</a>@endforeach</nav>@endif
@if($offers->isNotEmpty())
    <section class="shop-offers" aria-labelledby="shop-offers-title"><h2 id="shop-offers-title">Offers now</h2>
        <ul>@foreach($offers as $offer)<li><strong>{{ $offer->name }}</strong> @foreach(\App\Services\Shop\Offers::sentences($offer) as $sentence)<span>{{ $sentence }}</span> @endforeach</li>@endforeach</ul>
        <p class="muted">They count by themselves in your cart.@if(count($onOffer) > 0 && count($onOffer) < $products->count()) <a href="{{ route('shop', ['offer' => 1]) }}">See what is on offer</a>@endif</p></section>
@endif
@if($any)@include('shop.find')@endif
@if($products->isNotEmpty() || $others->isNotEmpty())
    @if($finder->isNarrowed())<p class="shop-count" role="status">{{ $products->isEmpty() ? 'Nothing in the shop fits what you asked for.' : $products->count().' '.\Illuminate\Support\Str::plural('product', $products->count()) }} <a href="{{ route('shop') }}">Show everything</a>@isset($asked['in'])<br><small>Prices compared in {{ \App\Support\Money::WORLD[$asked['in']] }}.</small>@endisset</p>@endif
    @if($others->isNotEmpty())<h2>Other products</h2>@endif
    <div class="price-choice">
        @include('partials.currency-choice', ['name' => 'shown-currency', 'shown' => $asked['in'] ?? null])
        @php($rows = $front ? array_filter(['Featured' => $front['featured'], 'New arrivals' => $front['arrivals'], 'Bestsellers' => $front['best'], 'Popular this week' => $front['week']], fn ($row) => $row->isNotEmpty()) : [])
        @php($top = ! $blocks->contains(fn ($b) => isset($b['found'])))
        @foreach($rows as $title => $row)
            <section class="shop-row" aria-label="{{ $title }}"><h2>{{ $title }}</h2>
                <div class="product-grid">@foreach($row as $product)@include('partials.product-card', ['level' => 3, 'atOnce' => $top && $loop->parent->first && $loop->index < 2])@endforeach</div></section>
        @endforeach
        @if($rows && $list->isNotEmpty())<h2>More products</h2>@endif
        <div class="product-grid">@foreach($list as $product)@include('partials.product-card', ['level' => $rows || $products->isEmpty() ? 3 : 2, 'atOnce' => $top && ! $rows && $loop->index < 2])@endforeach</div>
        {{ $list->links() }}
    </div>
@else
    <p class="room-empty">The shop opens with its first product.</p>
@endif
@if($said->isNotEmpty())
<section class="shop-said" aria-labelledby="said-title"><h2 id="said-title">What buyers say</h2>
    <ul class="review-list">@foreach($said as $review)<li><p><strong translate="no">{{ $review->name }}</strong> <span class="review-stars" aria-hidden="true">{{ str_repeat('★', $review->stars) }}{{ str_repeat('☆', 5 - $review->stars) }}</span> <span class="sr-only">{{ $review->stars }} out of 5 stars.</span> <a href="{{ $review->product->url() }}#reviews" translate="no">{{ $review->product->name }}</a></p><p>{{ \Illuminate\Support\Str::limit($review->text, 240) }}</p></li>@endforeach</ul>
    <p class="muted">The newest reviews, good or bad. Only people who bought it here can write one.</p></section>
@endif
@include('partials.shop-questions')
@if(\App\Support\ShopSwitch::Help->isOn())<p class="shop-help-link"><a href="{{ route('shop.help') }}">Help with orders, delivery and returns</a></p>@endif
@endsection
