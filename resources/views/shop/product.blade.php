@extends('layouts.public')
@php($summary = \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) ($product->summary ?? $product->description))), 160) ?: $product->name.' from The Naija Mirror shop.')
@section('title', $product->name.' | Shop | '.config('app.name'))
@section('description', $summary)
@section('canonical', $product->url())
@section('robots', \App\Support\Robots::for(true))
@php($state = $product->state())
@php($productData = array_filter(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'description' => $summary, 'url' => $product->url(), 'sku' => $product->sku ?? 'NM-'.$product->id, 'color' => $product->colour, 'gtin' => $product->barcode, 'material' => $product->specs['material'] ?? null,
    'brand' => ['@type' => 'Brand', 'name' => config('app.name')], 'image' => $pictures->map(fn ($m) => $m->url(1200))->values()->all(),
    'offers' => $product->price_minor !== null && $state !== \App\Models\Product::SOON ? ['@type' => 'Offer', 'availability' => 'https://schema.org/'.($state === \App\Models\Product::SOLD_OUT ? 'OutOfStock' : ($product->onlyLater() ? ($product->later()['kind'] === 'preorder' ? 'PreOrder' : 'BackOrder') : 'InStock')), 'itemCondition' => 'https://schema.org/NewCondition', 'price' => number_format($product->price_minor / 100, 2, '.', ''), 'priceCurrency' => $product->currency, 'url' => $product->url()] : null,
    // Only from approved reviews by buyers, the ones on this page.
    'aggregateRating' => $reviews ? ['@type' => 'AggregateRating', 'ratingValue' => $reviews['average'], 'reviewCount' => $reviews['count'], 'bestRating' => 5, 'worstRating' => 1] : null,
    'review' => $reviews ? $reviews['latest']->map(fn ($r) => ['@type' => 'Review', 'author' => ['@type' => 'Person', 'name' => $r->name], 'datePublished' => $r->created_at?->format('Y-m-d'), 'reviewBody' => $r->text, 'reviewRating' => ['@type' => 'Rating', 'ratingValue' => $r->stars, 'bestRating' => 5, 'worstRating' => 1]])->values()->all() : null]))
@section('schema')@include('partials.json-ld', ['data' => $productData])@include('partials.json-ld', ['data' => ['@context' => 'https://schema.org'] + app(\App\Services\Seo\SchemaBuilder::class)->breadcrumbList([['name' => 'Home', 'item' => route('home')], ['name' => 'Shop', 'item' => route('shop')], ['name' => $product->name, 'item' => $product->url()]])])@endsection
@section('content')
<div class="shop-bar">
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / <a href="{{ route('shop', ['type' => $product->type->value]) }}">{{ $product->type->label() }}</a></nav>
<p class="shop-cart-link"><a href="{{ route('shop.cart') }}">Your cart<span data-cart-shown></span></a></p>
</div>
<div class="price-choice">
<article class="product-page">
    @if($pictures->isNotEmpty())@include('partials.product-gallery')
    @else<div class="product-picture"><span class="product-blank">{{ $product->type->label() }}</span></div>@endif
    <div class="product-buy">
        <h1>{{ $product->name }}</h1>
        @if(session('care'))<p role="status" class="notice">{{ session('care') }}</p>@endif
        @if($reviews)<p><a href="#reviews">{{ $reviews['average'] }} out of 5, {{ $reviews['count'] }} {{ $reviews['count'] === 1 ? 'review' : 'reviews' }}</a></p>@endif
        @if($product->summary)<p class="product-summary">{{ $product->summary }}</p>@endif
        @if($product->isDesign())<p class="design-note">Design preview. These pictures show the design. They are not photos of a finished T-shirt.</p>@endif
        <p class="product-price">@include('partials.product-price')</p>
        @if(! $product->isFree())@include('partials.currency-choice', ['name' => 'shown-currency'])@endif
        @if($product->sample_path)<figure class="product-sample"><figcaption>Listen to a part of it</figcaption><audio controls preload="none" src="{{ route('shop.listen', $product->slug) }}"></audio></figure>@endif
        @if($errors->any())<p role="alert" class="notice">{{ $errors->first() }}</p>@endif
        @if($state === \App\Models\Product::ELSEWHERE)
            <a class="buy-button" href="{{ $product->buy_url }}" rel="noopener">{{ $product->type->buyLabel() }}</a>
            <p class="muted">You pay on the secure checkout page at {{ parse_url($product->buy_url, PHP_URL_HOST) }}.</p>
        @elseif($state === \App\Models\Product::ON_SITE)
            <form class="buy-form" method="post" action="{{ route('shop.cart.add') }}">
                @csrf <input type="hidden" name="product" value="{{ $product->id }}">
                @if($product->options)
                <fieldset class="size-choice"><legend>Size</legend>
                    @foreach(array_keys($product->options) as $size)
                    @php($left = $product->leftOf((string) $size))
                    @php($soon = $product->comesLater((string) $size))
                    <label><input type="radio" name="option" value="{{ $size }}" required @disabled($left === 0 && ! $soon) @checked(old('option') === (string) $size)> <span>{{ $size }}{{ $soon ? ' ('.mb_strtolower(\App\Models\Product::LATER[$product->later()['kind']]).')' : ($left === 0 ? ' (sold out)' : ($left !== null && $left <= 3 ? ' ('.$left.' left)' : '')) }}</span></label>
                    @endforeach
                </fieldset>
                @elseif($product->isPosted() && ! $product->comesLater(null) && $product->leftOf(null) !== null && $product->leftOf(null) <= 3)<p class="product-left">Only {{ $product->leftOf(null) }} left</p>
                @endif
                @if($product->hasLater())<p class="notice product-later"><strong>{{ $product->laterLabel() }}.</strong> {{ $product->later()['note'] }} You pay now.</p>@endif
                @if($product->size_guide)
                <details class="size-guide"><summary>Size guide</summary>
                    <table>
                        <thead><tr><th scope="col">Size</th><th scope="col">Width across the chest</th><th scope="col">Length</th></tr></thead>
                        <tbody>@foreach($product->size_guide as $size => $measures)<tr><th scope="row">{{ $size }}</th>@foreach($measures as $cm)<td>{{ $cm }} cm <span class="muted">{{ round($cm / 2.54, 1) }} in</span></td>@endforeach</tr>@endforeach</tbody>
                    </table>
                    <p>Lay a T-shirt that fits you flat and measure it, then pick the size closest to it.</p>
                </details>
                @endif
                @if($product->isPosted())<div class="buy-quantity"><label for="buy-quantity">How many</label>  <input id="buy-quantity" type="number" data-steps name="quantity" value="{{ old('quantity', 1) }}" min="1" max="{{ \App\Support\Cart::MAX_QUANTITY }}" inputmode="numeric"></div>@endif
                <button class="buy-button">Add to cart</button>
                <button class="save-later" name="save" value="1" formnovalidate>Save for later</button>
            </form>
            @if($product->isPosted())<dl class="order-lines product-delivery">@include('partials.delivery-prices', ['products' => [$product], 'currencies' => $deliveryCurrencies])</dl><p class="muted">One delivery price for the whole order.</p>
            @else<p class="muted">You download it right after you pay, and we email you the link. {{ strtoupper(pathinfo((string) $product->file_name, PATHINFO_EXTENSION)) }} file, {{ max(0.1, round($product->file_size / 1048576, 1)) }} MB.</p>@endif
            @if(\App\Support\Shop::terms())<details class="product-terms"><summary>{{ $product->isPosted() ? 'Delivery and returns' : 'Returns' }}</summary><p>{!! nl2br(e(\App\Support\Shop::terms())) !!}</p></details>@endif
            @if(! $product->isFree() && \App\Support\Shop::gateway()?->key() === 'paystack')<p class="muted">You pay on Paystack’s secure page. No account needed.</p>@endif
        @else
            <p class="product-soon">{{ $state === \App\Models\Product::SOLD_OUT ? 'Sold out' : 'Available soon' }}</p>
            <form method="post" action="{{ route('shop.cart.add') }}">@csrf <input type="hidden" name="product" value="{{ $product->id }}"><button class="save-later" name="save" value="1">Save for later</button></form>
        @endif
        @includeWhen($wishes, 'partials.product-wish')
        @if($product->hasStudio())<p><a class="design-link" href="{{ route('shop.design', $product->slug) }}">Design your own</a></p>@endif
        @if($product->facts())<ul class="product-facts">@foreach($product->facts() as $fact)<li>{{ $fact }}</li>@endforeach</ul>@endif
        @if($product->colour || $product->specs || $product->collection_id)<dl class="product-specs">
            @if($product->colour)<div><dt>Colour</dt><dd>{{ $product->colour }}</dd></div>@endif
            @foreach(\App\Models\Product::SPECS as $key => $label)@isset($product->specs[$key])<div><dt>{{ $label }}</dt><dd>{{ $product->specs[$key] }}</dd></div>@endisset @endforeach
            @if($product->collection_id && $product->collection)<div><dt>Collection</dt><dd><a href="{{ $product->collection->url() }}">{{ $product->collection->name }}</a></dd></div>@endif
        </dl>@endif
        @if($product->description)<div class="product-about">{!! nl2br(e($product->description)) !!}</div>@endif
    </div>
</article>
@includeWhen($reviews || $mine || $mayReview, 'partials.product-reviews')
@include('partials.shop-questions')
@if($others->isNotEmpty())
    <section class="shop-shelf" aria-labelledby="others-title">
        <div class="room-head"><h2 id="others-title">More from the shop</h2></div>
        <div class="product-grid">@foreach($others as $product)@include('partials.product-card', ['level' => 3])@endforeach</div>
    </section>
@endif
</div>
@endsection
