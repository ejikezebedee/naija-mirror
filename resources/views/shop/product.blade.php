@extends('layouts.public')
@php($photo = $product->media?->isPublic() ? $product->media : null)
@php($summary = \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) $product->description)), 160) ?: $product->name.' from The Naija Mirror shop.')
@section('title', $product->name.' | Shop | '.config('app.name'))
@section('description', $summary)
@section('canonical', $product->url())
@section('robots', \App\Support\Robots::for(true))
@php($productData = array_filter(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'description' => $summary, 'url' => $product->url(), 'image' => $photo?->url(1200),
    'offers' => $product->price_minor !== null && in_array($product->state(), [\App\Models\Product::ON_SITE, \App\Models\Product::ELSEWHERE], true) ? ['@type' => 'Offer', 'price' => number_format($product->price_minor / 100, 2, '.', ''), 'priceCurrency' => $product->currency, 'url' => $product->url()] : null]))
@section('schema')@include('partials.json-ld', ['data' => $productData])@endsection
@section('content')
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / <a href="{{ route('shop', ['type' => $product->type->value]) }}">{{ $product->type->label() }}</a></nav>
<div class="price-choice">
<article class="product-page">
    <div class="product-picture">
        @if($photo){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($photo, $photo->alt ?: $product->name, '(min-width: 901px) 620px, calc(100vw - 32px)', false, true) !!}
        @else<span class="product-blank">{{ $product->type->label() }}</span>@endif
    </div>
    <div class="product-buy">
        <h1>{{ $product->name }}</h1>
        <p class="product-price">@include('partials.product-price')</p>
        @if(! $product->isFree())@include('partials.currency-choice', ['name' => 'shown-currency'])@endif
        @if($errors->any())<p role="alert" class="notice">{{ $errors->first() }}</p>@endif
        @php($state = $product->state())
        @if($state === \App\Models\Product::ELSEWHERE)
            <a class="buy-button" href="{{ $product->buy_url }}" rel="noopener">{{ $product->type->buyLabel() }}</a>
            <p class="muted">You pay on the secure checkout page at {{ parse_url($product->buy_url, PHP_URL_HOST) }}.</p>
        @elseif($state === \App\Models\Product::ON_SITE)
            <form class="buy-form" method="post" action="{{ route('shop.cart.add') }}">
                @csrf <input type="hidden" name="product" value="{{ $product->id }}">
                @if($product->options)
                <fieldset class="size-choice"><legend>Size</legend>
                    @foreach($product->options as $size => $left)<label><input type="radio" name="option" value="{{ $size }}" required @disabled($left === 0) @checked(old('option') === (string) $size)> <span>{{ $size }}{{ $left === 0 ? ' (sold out)' : '' }}</span></label>@endforeach
                </fieldset>
                @endif
                @if($product->isPosted())<label class="buy-quantity">How many <input type="number" name="quantity" value="{{ old('quantity', 1) }}" min="1" max="{{ \App\Support\Cart::MAX_QUANTITY }}" inputmode="numeric"></label>@endif
                <button class="buy-button">Add to cart</button>
            </form>
            <p class="muted">{{ $product->isPosted() ? 'We send it to you by post. You see the delivery price in your cart.' : 'You download it right after you pay, and we email you the link.' }}</p>
        @else
            <p class="product-soon">{{ $state === \App\Models\Product::SOLD_OUT ? 'Sold out' : 'Available soon' }}</p>
        @endif
        @if($product->description)<div class="product-about">{!! nl2br(e($product->description)) !!}</div>@endif
    </div>
</article>
@if($others->isNotEmpty())
    <section class="shop-shelf" aria-labelledby="others-title">
        <div class="room-head"><h2 id="others-title">More from the shop</h2></div>
        <div class="product-grid">@foreach($others as $product)@include('partials.product-card', ['level' => 3])@endforeach</div>
    </section>
@endif
</div>
@endsection
