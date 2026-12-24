{{-- A product in the shop. $level = heading level; $currencies = the currency choices on the page, if it has them. --}}
@php($level = $level ?? 2)
@php($state = $product->state())
<article class="product product-{{ $product->type->value }}">
    <a class="product-picture" href="{{ $product->url() }}" tabindex="-1" aria-hidden="true">
        @if($product->media?->isPublic()){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($product->media, '', \App\Support\ImageSizes::CARD, true, false, 800) !!}
        @else<span class="product-blank">{{ $product->type->label() }}</span>@endif
    </a>
    @if($product->isDesign())<p class="design-note">Design preview</p>@endif
    <h{{ $level }}><a href="{{ $product->url() }}">{{ $product->name }}</a></h{{ $level }}>
    <p class="product-price">@include('partials.product-price')
        @if($state === \App\Models\Product::SOON)<span class="product-soon">Available soon</span>@elseif($state === \App\Models\Product::SOLD_OUT)<span class="product-soon">Sold out</span>@endif</p>
</article>
