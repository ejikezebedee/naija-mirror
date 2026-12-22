{{-- A product in the shop. $level = heading level. --}}
@php($level = $level ?? 2)
<article class="product product-{{ $product->type->value }}">
    <a class="product-picture" href="{{ $product->url() }}" tabindex="-1" aria-hidden="true">
        @if($product->media?->isPublic()){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($product->media, '', \App\Support\ImageSizes::CARD, true, false, 800) !!}
        @else<span class="product-blank">{{ $product->type->label() }}</span>@endif
    </a>
    <h{{ $level }}><a href="{{ $product->url() }}">{{ $product->name }}</a></h{{ $level }}>
    <p class="product-price">{{ $product->priceLabel() ?? '' }}@unless($product->buy_url)<span class="product-soon">Available soon</span>@endunless
        @if($product->otherPricesLabel())<span class="product-also">{{ $product->otherPricesLabel() }}</span>@endif</p>
</article>
