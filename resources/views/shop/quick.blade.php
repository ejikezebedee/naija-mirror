{{-- The quick look: what is needed to choose and buy, without leaving the list. shop.js shows it in a dialog. --}}
@php($quick = true)
@php($state = $product->stateShown())
<div class="quick-page price-choice">
    <div class="quick-picture">@if($product->media?->isPublic()){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($product->media, $product->name.', front', '(min-width: 721px) 400px, calc(100vw - 32px)', false, false) !!}@else<span class="product-blank">{{ $product->type->label() }}</span>@endif</div>
    <div class="product-buy">
        <h2 tabindex="-1" translate="no">{{ $product->name }}</h2>
        @if($product->summary)<p class="product-summary">{{ $product->summary }}</p>@endif
        @if($product->isDesign())<p class="design-note">Design preview. These pictures show the design. They are not photos of a finished T-shirt.</p>@endif
        <p class="product-price">@include('partials.product-price')</p>
        @if($state === \App\Models\Product::ON_SITE)@include('partials.product-form', ['id' => 'quick-quantity'])
        @elseif($state === \App\Models\Product::ELSEWHERE)<a class="buy-button" href="{{ $product->buy_url }}" rel="noopener">{{ $product->type->buyLabel() }}</a>
        @else<p class="product-soon">{{ $state === \App\Models\Product::SOLD_OUT ? 'Sold out' : 'Available soon' }}</p>@endif
        <p><a class="quick-more" href="{{ $product->url() }}">See everything about it</a></p>
    </div>
</div>
