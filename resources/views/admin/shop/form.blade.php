@extends('layouts.admin')
@section('title', $product->exists ? 'Change product' : 'Add a product')
@section('content')
@php($prices = $product->prices())
@php($sizes = collect($product->options ?? [])->map(fn ($left, $size) => $left === null ? $size : $size.': '.$left)->join("\n"))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>{{ $product->exists ? $product->name : 'Add a product' }}</h1></div>@if($product->exists && $product->published)<a href="{{ $product->url() }}">See it in the shop</a>@endif</div>
@if($product->exists && ($missing = $product->missing()) !== [])<div class="notice">Not on sale yet. Needs {{ implode(', ', $missing) }}.</div>@endif
<form class="panel" method="post" enctype="multipart/form-data" action="{{ $product->exists ? route('admin.shop.update', $product) : route('admin.shop.store') }}">
    @csrf @if($product->exists)@method('PUT')@endif
    <label>Name<input name="name" required maxlength="160" value="{{ old('name', $product->name) }}"></label>
    <label>Kind<select name="type">@foreach(\App\Enums\ProductType::cases() as $kind)<option value="{{ $kind->value }}" @selected(old('type', $product->type?->value) === $kind->value)>{{ $kind->label() }}</option>@endforeach</select></label>
    <fieldset class="price-boxes"><legend>Your price</legend>
        @foreach(\App\Support\Money::WORLD as $code => $name)<label>{{ $name }} ({{ \App\Support\Money::CURRENCIES[$code] }})<input type="number" name="prices[{{ $code }}]" min="0" step="0.01" value="{{ old('prices.'.$code, isset($prices[$code]) ? number_format($prices[$code] / 100, 2, '.', '') : '') }}"></label>@endforeach
    </fieldset>
    <p class="muted">You choose every price. The site never changes one or works one out. An empty box is not offered; 0 means free.</p>
    <label>Picture (JPEG, PNG or WebP)<input type="file" name="picture" accept="image/jpeg,image/png,image/webp"></label>
    @if($product->media?->isPublic())<figure class="cover-preview"><img src="{{ $product->media->url(480) }}" width="240" alt="Current picture"></figure>@endif
    <label>About this product<textarea name="description" rows="6" maxlength="5000">{{ old('description', $product->description) }}</textarea></label>
    <div data-file-upload data-url="{{ route('admin.shop.file') }}" data-chunk-bytes="{{ (int) config('media.audio_chunk_kb') * 1024 }}" data-max-bytes="{{ \App\Services\Shop\ProductFiles::maxBytes() }}">
        <label>Songs and digital products: the file buyers get (up to {{ intdiv(\App\Services\Shop\ProductFiles::maxBytes(), 1048576) }} MB; several files = one zip)<input type="file" accept="{{ collect(\App\Services\Shop\ProductFiles::TYPES)->map(fn ($t) => '.'.$t)->join(',') }}"></label>
        <input type="hidden" name="file_token" value="{{ old('file_token') }}">
        <progress max="100" value="0" hidden aria-label="Upload progress"></progress>
        <p data-status role="status" class="muted">{{ old('file_token') ? 'Your file is uploaded.' : ($product->file_name ? 'Now: '.$product->file_name.'. Choose a new file only to replace it.' : 'Only people who paid can download it.') }}</p>
    </div>
    <input type="hidden" name="sizes_were" value="{{ old('sizes_were', $sizes) }}"><input type="hidden" name="stock_was" value="{{ old('stock_was', $product->stock) }}">
    <div class="field-pair">
        <label>T-shirts: sizes, one on each line. Add how many you have after a colon<textarea name="sizes" rows="5" maxlength="1000" placeholder="S: 10&#10;M: 10&#10;L">{{ old('sizes', $sizes) }}</textarea></label>
        <label>No sizes? How many you have (empty = no limit)<input type="number" name="stock" min="0" max="1000000" value="{{ old('stock', $product->stock) }}"></label>
    </div>
    <label>Sell it on another site instead (optional link; then buyers pay there, not here)<input type="url" name="buy_url" maxlength="2048" placeholder="https://" value="{{ old('buy_url', $product->buy_url) }}"></label>
    <label>Order in the shop (lower numbers first)<input type="number" name="position" min="0" max="9999" value="{{ old('position', $product->position ?? 0) }}"></label>
    <input type="hidden" name="published" value="0">
    <label class="check"><input type="checkbox" name="published" value="1" @checked(old('published', $product->published))> Show it in the shop</label>
    <button class="primary">Save</button>
</form>
@if($product->exists)
    <form class="panel" method="post" action="{{ route('admin.shop.destroy', $product) }}">@csrf @method('DELETE')<p>Deleting removes the product and its page for good. To take it away for a while, untick “Show it in the shop” instead.</p><button>Delete product</button></form>
@endif
@endsection
