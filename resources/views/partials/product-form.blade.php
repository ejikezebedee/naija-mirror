{{-- Size, number and "Add to cart" of a product that can be bought here: on its own page and in the quick look, which gives
     its own $id because both can stand on one page. --}}
@php($id = $id ?? 'buy-quantity')
<form class="buy-form" method="post" action="{{ route('shop.cart.add') }}"@if($quick ?? false) data-add @endif>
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
    @includeWhen($product->said()?->chart || $product->size_guide, 'partials.product-sizes', ['chart' => $product->said()?->chart])
    @if($product->isPosted())<div class="buy-quantity"><label for="{{ $id }}">How many</label>  <input id="{{ $id }}" type="number" data-steps name="quantity" value="{{ old('quantity', 1) }}" min="1" max="{{ \App\Support\Cart::MAX_QUANTITY }}" inputmode="numeric"></div>@endif
    <button class="buy-button">Add to cart</button>
    <button class="save-later" name="save" value="1" formnovalidate>Save for later</button>
</form>
