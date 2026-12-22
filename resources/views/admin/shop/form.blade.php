@extends('layouts.admin')
@section('title', $product->exists ? 'Change product' : 'Add a product')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>{{ $product->exists ? $product->name : 'Add a product' }}</h1></div>@if($product->exists && $product->published)<a href="{{ $product->url() }}">See it in the shop</a>@endif</div>
<form class="panel" method="post" enctype="multipart/form-data" action="{{ $product->exists ? route('admin.shop.update', $product) : route('admin.shop.store') }}">
    @csrf @if($product->exists)@method('PUT')@endif
    <label>Name<input name="name" required maxlength="160" value="{{ old('name', $product->name) }}"></label>
    <label>Kind<select name="type">@foreach(\App\Enums\ProductType::cases() as $kind)<option value="{{ $kind->value }}" @selected(old('type', $product->type?->value) === $kind->value)>{{ $kind->label() }}</option>@endforeach</select></label>
    <div class="field-pair">
        <label>Price at your checkout (empty = no price shown, 0 = free)<input type="number" name="price" min="0" step="0.01" value="{{ old('price', $product->price_minor === null ? '' : number_format($product->price_minor / 100, 2, '.', '')) }}"></label>
        <label>Currency<select name="currency">@foreach(\App\Models\Product::CURRENCIES as $code => $sign)<option value="{{ $code }}" @selected(old('currency', $product->currency) === $code)>{{ $code }} ({{ $sign }})</option>@endforeach</select></label>
    </div>
    <div class="field-pair">
        @foreach(\App\Support\Money::WORLD as $code => $name)<label>Also show in {{ $code === 'USD' ? $name : mb_strtolower($name) }} ({{ \App\Support\Money::CURRENCIES[$code] }}, optional)<input type="number" name="other[{{ $code }}]" min="0" step="0.01" value="{{ old('other.'.$code, isset($product->other_prices[$code]) ? number_format($product->other_prices[$code] / 100, 2, '.', '') : '') }}"></label>@endforeach
    </div>
    <p class="muted">These help buyers in other countries. They see “About”, because your checkout charges the first price.</p>
    <label>Picture (JPEG, PNG or WebP)<input type="file" name="picture" accept="image/jpeg,image/png,image/webp"></label>
    @if($product->media?->isPublic())<figure class="cover-preview"><img src="{{ $product->media->url(480) }}" width="240" alt="Current picture"></figure>@endif
    <label>About this product<textarea name="description" rows="6" maxlength="5000">{{ old('description', $product->description) }}</textarea></label>
    <label>Checkout link (where the buyer pays; empty = “Available soon”)<input type="url" name="buy_url" maxlength="2048" placeholder="https://" value="{{ old('buy_url', $product->buy_url) }}"></label>
    <label>Order in the shop (lower numbers first)<input type="number" name="position" min="0" max="9999" value="{{ old('position', $product->position ?? 0) }}"></label>
    <input type="hidden" name="published" value="0">
    <label class="check"><input type="checkbox" name="published" value="1" @checked(old('published', $product->published))> Show it in the shop</label>
    <button class="primary">Save</button>
</form>
@if($product->exists)
    <form class="panel" method="post" action="{{ route('admin.shop.destroy', $product) }}">@csrf @method('DELETE')<p>Deleting removes the product and its page for good. To take it away for a while, untick “Show it in the shop” instead.</p><button>Delete product</button></form>
@endif
@endsection
