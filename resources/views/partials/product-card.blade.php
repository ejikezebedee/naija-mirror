{{-- A product in the shop. $level = heading level; $currencies = the currency choices on the page, if it has them;
     $atOnce = the picture stands at the top of the page, so it does not wait until somebody scrolls. --}}
@php($level = $level ?? 2)
@php($state = $product->stateShown())
<article class="product product-{{ $product->type->value }}">
    <a class="product-picture" href="{{ $product->url() }}" tabindex="-1" aria-hidden="true">
        @if($product->media?->isPublic()){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($product->media, '', \App\Support\ImageSizes::PRODUCT, ! ($atOnce ?? false), false, 800) !!}
        @else<span class="product-blank">{{ $product->type->label() }}</span>@endif
    </a>
    @isset($product->specs['edition'])<p class="product-edition">Limited edition</p>@endisset
    @if($product->isDesign())<p class="design-note">Design preview</p>@endif
    <h{{ $level }}><a href="{{ $product->url() }}" translate="no">{{ $product->name }}</a></h{{ $level }}>
    <p class="product-price">@include('partials.product-price')
        @if($state === \App\Models\Product::SOON)<span class="product-soon">Available soon</span>@elseif($state === \App\Models\Product::SOLD_OUT)<span class="product-soon">Sold out</span>@endif</p>
    @isset($stars[$product->id])<p class="product-stars"><span aria-hidden="true">★</span> {{ $stars[$product->id]['average'] }} out of 5 <span class="muted">({{ $stars[$product->id]['count'] }})</span></p>@endisset
    @isset($onOffer[$product->id])<p class="product-offer">{{ $onOffer[$product->id][0]->name }}</p>@endisset
    @if($quick ?? false)<div class="product-quick">
        @if($state === \App\Models\Product::ON_SITE && ! $product->options)<form method="post" action="{{ route('shop.cart.add') }}" data-add>@csrf <input type="hidden" name="product" value="{{ $product->id }}"><button>Add to cart<span class="sr-only" translate="no">: {{ $product->name }}</span></button></form>@endif
        <a href="{{ $product->url() }}" data-quick="{{ route('shop.quick', $product->slug) }}">{{ $state === \App\Models\Product::ON_SITE && $product->options ? 'Choose a size' : 'Quick look' }}<span class="sr-only" translate="no">: {{ $product->name }}</span></a>
    </div>@endif
</article>
