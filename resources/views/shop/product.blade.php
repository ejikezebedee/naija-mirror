@extends('layouts.public')
@php($summary = \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) ($product->summary ?? $product->description))), 160) ?: $product->name.' from The Naija Mirror shop.')
@section('title-keep', '1')
@section('title', $product->name.' | Shop | '.config('app.name'))
@section('description', $summary)
@section('canonical', $product->url())
@section('robots', \App\Support\Robots::for(true))
@php($state = $product->stateShown())
@php($productData = array_filter(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'description' => $summary, 'url' => $product->url(), 'sku' => $product->sku ?? 'NM-'.$product->id, 'color' => $product->colour, 'gtin' => $product->barcode, 'material' => $product->said()?->madeOf() ?? $product->specs['material'] ?? null,
    'brand' => ['@type' => 'Brand', 'name' => $product->specs['brand'] ?? config('app.name')], 'image' => $pictures->map(fn ($m) => $m->url(1200))->values()->all(),
    'offers' => $product->price_minor !== null && $state !== \App\Models\Product::SOON ? ['@type' => 'Offer', 'availability' => 'https://schema.org/'.($state === \App\Models\Product::SOLD_OUT ? 'OutOfStock' : ($product->onlyLater() ? ($product->later()['kind'] === 'preorder' ? 'PreOrder' : 'BackOrder') : 'InStock')), 'itemCondition' => 'https://schema.org/NewCondition', 'price' => number_format($product->price_minor / 100, 2, '.', ''), 'priceCurrency' => $product->currency, 'url' => $product->url()] : null,
    // Only from approved reviews by buyers, the ones on this page.
    'aggregateRating' => $reviews ? ['@type' => 'AggregateRating', 'ratingValue' => $reviews['average'], 'reviewCount' => $reviews['count'], 'bestRating' => 5, 'worstRating' => 1] : null,
    'review' => $reviews ? $reviews['latest']->map(fn ($r) => ['@type' => 'Review', 'author' => ['@type' => 'Person', 'name' => $r->name], 'datePublished' => $r->created_at?->format('Y-m-d'), 'reviewBody' => $r->text, 'reviewRating' => ['@type' => 'Rating', 'ratingValue' => $r->stars, 'bestRating' => 5, 'worstRating' => 1]])->values()->all() : null]))
@section('schema')@include('partials.json-ld', ['data' => $productData])@include('partials.json-ld', ['data' => ['@context' => 'https://schema.org'] + app(\App\Services\Seo\SchemaBuilder::class)->breadcrumbList([['name' => 'Home', 'item' => route('home')], ['name' => 'Shop', 'item' => route('shop')], ['name' => $product->name, 'item' => $product->url()]])])@endsection
@section('content')
@php($quick = \App\Support\ShopSwitch::Quick->isOn())
@include('partials.shop-head')
@isset($preview)<p class="notice" role="status">Only you and your colleagues see this page. {{ $product->published ? 'This product is in the shop.' : 'Buyers do not see this product yet, so nothing can be bought here.' }} <a href="{{ route('admin.shop.edit', $product) }}">Back to the product</a></p>@endisset
<div class="shop-bar">
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / <a href="{{ route('shop', ['type' => $product->type->value]) }}">{{ $product->type->label() }}</a></nav>
<p class="shop-cart-link"><a href="{{ route('shop.cart') }}"@if($quick) data-drawer="{{ route('shop.cart.drawer') }}" @endif>Your cart<span data-cart-shown></span></a></p>
</div>
<div class="price-choice">
<article class="product-page">
    @if($pictures->isNotEmpty())@include('partials.product-gallery')
    @else<div class="product-picture"><span class="product-blank">{{ $product->type->label() }}</span></div>@endif
    <div class="product-buy">
        <h1 translate="no">{{ $product->name }}</h1>
        @include('partials.product-recall')
        @if(session('care'))<p role="status" class="notice">{{ session('care') }}</p>@endif
        @if($reviews)<p><a href="#reviews">{{ $reviews['average'] }} out of 5, {{ $reviews['count'] }} {{ $reviews['count'] === 1 ? 'review' : 'reviews' }}</a></p>@endif
        @if($product->summary)<p class="product-summary">{{ $product->summary }}</p>@endif
        @if($product->isDesign())<p class="design-note">Design preview. These pictures show the design. They are not photos of a finished T-shirt.</p>@endif
        <p class="product-price">@include('partials.product-price')</p>
        @if(! $product->isFree())@include('partials.currency-choice', ['name' => 'shown-currency'])@endif
        @foreach($offers as $offer)<p class="product-offer"><strong>{{ $offer->name }}</strong> @foreach(\App\Services\Shop\Offers::sentences($offer) as $sentence)<span>{{ $sentence }}</span> @endforeach</p>@endforeach
        @if($product->sample_path)<figure class="product-sample"><figcaption>Listen to a part of it</figcaption><audio controls preload="none" src="{{ route('shop.listen', $product->slug) }}"></audio></figure>@endif
        @if($errors->any())<p role="alert" class="notice">{{ $errors->first() }}</p>@endif
        @if($state === \App\Models\Product::ELSEWHERE)
            <a class="buy-button" href="{{ $product->buy_url }}" rel="noopener">{{ $product->type->buyLabel() }}</a>
            <p class="muted">You pay on the secure checkout page at {{ parse_url($product->buy_url, PHP_URL_HOST) }}.</p>
        @elseif($state === \App\Models\Product::ON_SITE)
            @include('partials.product-form')
            @if($product->isPosted())<dl class="order-lines product-delivery">@include('partials.delivery-prices', ['products' => [$product], 'currencies' => $deliveryCurrencies])</dl><p class="muted">One delivery price for the whole order.</p>
            @else<p class="muted">You download it right after you pay, and we email you the link. {{ strtoupper(pathinfo((string) $product->file_name, PATHINFO_EXTENSION)) }} file, {{ max(0.1, round($product->file_size / 1048576, 1)) }} MB.</p>@include('partials.file-rules')@endif
            @if(\App\Support\Shop::terms())<details class="product-terms"><summary>{{ $product->isPosted() ? 'Delivery and returns' : 'Returns' }}</summary><p>{!! nl2br(e(\App\Support\Shop::terms())) !!}</p></details>@endif
            @if(! $product->isFree() && \App\Support\Shop::gateway()?->key() === 'paystack')<p class="muted">You pay on Paystack’s secure page. No account needed.</p>@endif
        @else
            <p class="product-soon">{{ $state === \App\Models\Product::SOLD_OUT ? 'Sold out' : 'Available soon' }}</p>
            <form method="post" action="{{ route('shop.cart.add') }}">@csrf <input type="hidden" name="product" value="{{ $product->id }}"><button class="save-later" name="save" value="1">Save for later</button></form>
        @endif
        @includeWhen($gone !== [], 'partials.product-back')
        @includeWhen($wishes, 'partials.product-wish')
        @if($product->hasStudio())<p><a class="design-link" href="{{ route('shop.design', $product->slug) }}">Design your own</a></p>@endif
        @if($product->facts())<ul class="product-facts">@foreach($product->facts() as $fact)<li>{{ $fact }}</li>@endforeach</ul>@endif
        @includeWhen($product->said()?->speaks() && $product->isPosted(), 'partials.product-label', ['label' => $product->said()])
        @php($specs = array_diff_key($product->specs ?? [], $product->said()?->instead() ?? []))
        @if($product->colour || $specs || $product->collection_id)<dl class="product-specs">
            @if($product->colour)<div><dt>Colour</dt><dd>{{ $product->colour }}</dd></div>@endif
            @foreach(\App\Models\Product::SPECS as $key => $label)@isset($specs[$key])<div><dt>{{ $label }}</dt><dd>{{ $specs[$key] }}</dd></div>@endisset @endforeach
            @if($product->collection_id && $product->collection)<div><dt>Collection</dt><dd><a href="{{ $product->collection->url() }}" translate="no">{{ $product->collection->name }}</a></dd></div>@endif
        </dl>@endif
        @if($product->description)<div class="product-about">{!! nl2br(e($product->description)) !!}</div>@endif
        @if(\App\Support\ShopSwitch::Discover->isOn())<p><a class="design-link" href="{{ route('shop.compare', ['p' => [$product->slug]]) }}">Compare with others</a></p>@endif
        @include('partials.product-share')
    </div>
</article>
@includeWhen($reviews || $mine || $mayReview, 'partials.product-reviews')
@include('partials.shop-questions')
@php($slug = $product->slug)
@if($together->isNotEmpty())
    <section class="shop-shelf" aria-labelledby="together-title">
        <div class="room-head"><h2 id="together-title">Often bought together</h2></div>
        <div class="product-grid">@foreach($together as $product)@include('partials.product-card', ['level' => 3])@endforeach</div>
    </section>
@endif
@if($others->isNotEmpty())
    <section class="shop-shelf" aria-labelledby="others-title">
        <div class="room-head"><h2 id="others-title">More from the shop</h2></div>
        <div class="product-grid">@foreach($others as $product)@include('partials.product-card', ['level' => 3])@endforeach</div>
    </section>
@endif
@if(\App\Support\ShopSwitch::Looked->isOn())<div data-seen="{{ route('shop.seen', ['not' => $slug]) }}"></div>@endif
</div>
@endsection
