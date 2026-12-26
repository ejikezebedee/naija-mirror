{{-- A product's price in every currency the owner filled in; the currency choice on the page picks one. $currencies = the
     choices on this page: a product without a price in one of them shows its first price there. --}}
@php($own = $product->prices())
@if($product->isFree())<span>Free</span>
@elseif($own === [])@if($product->priceLabel())<span>{{ $product->priceLabel() }}</span>@endif
@else
    @foreach(($currencies ?? []) ?: array_keys($own) as $code)<span data-price-in="{{ $code }}">{{ $product->priceLabelIn(isset($own[$code]) ? $code : array_key_first($own)) }}</span> @endforeach
    @foreach(($currencies ?? []) ?: array_keys($own) as $code)@php($shown = isset($own[$code]) ? $code : array_key_first($own))@php($before = \App\Services\Shop\Legal\PriceMemory::before($product, $shown))@if($before !== null)<span class="price-before" data-price-in="{{ $code }}">Reduced. The lowest price in the 30 days before was {{ \App\Support\Money::label($before, $shown) }}.</span>@endif @endforeach
@endif
