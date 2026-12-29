@extends('layouts.admin')
@section('title', $product->exists ? 'Change product' : 'Add a product')
@section('content')
@php($prices = $product->prices())
@php($guide = collect($product->size_guide ?? [])->map(fn ($cm, $size) => $size.': '.$cm[0].' x '.$cm[1])->join("\n"))
@php($pictures = $product->exists ? $product->gallery() : collect())
@php($chosen = ['front' => $product->media_id] + ($product->pictures ?? []))
@php($newsOnly = array_filter($chosen) === [] || ! \App\Models\Media::ready() ? [] : \App\Models\Media::query()->whereKey(array_filter($chosen))->where('news_only', true)->pluck('id')->all())
@php($sizes = collect($product->options ?? [])->map(fn ($left, $size) => $left === null ? $size : $size.': '.$left)->join("\n"))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>{{ $product->exists ? $product->name : 'Add a product' }}</h1></div>@if($product->exists && $product->published)<a href="{{ $product->url() }}">See it in the shop</a>@elseif($product->exists)<a href="{{ route('admin.shop.preview', $product) }}">See it as buyers will</a>@endif</div>
@if($product->archived_at)<div class="notice">Archived on {{ $product->archived_at->format('j F Y') }}. Bring it back before you change it.<form method="post" action="{{ route('admin.shop.restore', $product) }}">@csrf<button>Bring it back</button></form></div>@endif
@if($product->exists && ! $product->archived_at && ($missing = $product->missing()) !== [])<div class="notice">Not on sale yet. Needs {{ implode(', ', $missing) }}.</div>@endif
@if($product->exists && ! $product->archived_at && auth()->user()->canAccess('shop.books') && ($warnings = app(\App\Services\Shop\Finance\Margins::class)->warnings($product)) !== [])<div class="notice">@include('admin.shop.books-warnings', ['link' => false])<a href="{{ route('admin.shop.books.profit') }}">See the numbers</a></div>@endif
<form class="panel" method="post" enctype="multipart/form-data" data-once action="{{ $product->exists ? route('admin.shop.update', $product) : route('admin.shop.store') }}">
    @csrf @if($product->exists)@method('PUT')@endif
    <label>Name<input name="name" required maxlength="160" value="{{ old('name', $product->name) }}"></label>
    <label>Your code for it (optional, like TNM-001; every size gets its own ending)<input name="sku" maxlength="40" autocomplete="off" value="{{ old('sku', $product->sku) }}"></label>
    <label>Kind<select name="type">@foreach(\App\Enums\ProductType::cases() as $kind)<option value="{{ $kind->value }}" @selected(old('type', $product->type?->value) === $kind->value)>{{ $kind->label() }}</option>@endforeach</select></label>
    <fieldset class="price-boxes"><legend>Your price</legend>
        @foreach(\App\Support\Money::WORLD as $code => $name)<label>{{ $name }} ({{ \App\Support\Money::CURRENCIES[$code] }})<input type="text" inputmode="decimal" name="prices[{{ $code }}]" maxlength="20" autocomplete="off" value="{{ old('prices.'.$code, isset($prices[$code]) ? number_format($prices[$code] / 100, 2, '.', '') : '') }}"></label>@endforeach
    </fieldset>
    <p class="muted">You choose every price. Write it like 39.99. The site never changes one or works one out. An empty box is not offered; 0 means free.</p>
    <fieldset class="side-boxes"><legend>Pictures (JPEG, PNG or WebP)</legend>
        @foreach(\App\Models\Product::VIEWS as $view => $label)
        <div>
            <label>{{ ['front' => 'Front (the main picture)', 'worn' => 'Worn by a person', 'detail' => 'Close-up of the print'][$view] ?? $label }}@isset($pictures[$view])<img src="{{ $pictures[$view]->url(480) }}" width="160" height="160" alt="{{ $label }} now">@endisset
            <input type="file" name="{{ $view === 'front' ? 'picture' : 'pictures['.$view.']' }}" accept="image/jpeg,image/png,image/webp" data-shrink></label>
            @if($view !== 'front' && isset($product->pictures[$view]))<label class="check"><input type="checkbox" name="remove_pictures[]" value="{{ $view }}"> Take this picture away</label>@endif
            @if(in_array($chosen[$view] ?? 0, $newsOnly, true))<p class="error">News only: not shown in the shop. Choose another picture.</p>@endif
        </div>
        @endforeach
    </fieldset>
    <p class="muted">Buyers want to see the front and the back, and the T-shirt on a person. Square pictures look best. Only the front is needed.</p>
    @if($catalogue = \App\Models\Product::hasCatalogue())
    <input type="hidden" name="design_preview" value="0">
    <label class="check"><input type="checkbox" name="design_preview" value="1" @checked(old('design_preview', $product->design_preview))> For a T-shirt: these pictures are designs, not photos of the real shirt. The shop then says “Design preview”</label>
    <label>One short line about it (optional, also shown by Google)<input name="summary" maxlength="200" value="{{ old('summary', $product->summary) }}"></label>
    @endif
    <label>About this product<textarea name="description" rows="6" maxlength="5000">{{ old('description', $product->description) }}</textarea></label>
    <label>Good to know, one short fact on each line (optional)<textarea name="details" rows="4" maxlength="2000" placeholder="100% cotton&#10;Machine wash cold">{{ old('details', $product->details) }}</textarea></label>
    @if($catalogue)
    <div class="field-pair">
        <label>Colour (optional)<input name="colour" maxlength="60" value="{{ old('colour', $product->colour) }}"></label>
        <label>Collection<select name="collection_id"><option value="">None</option>@foreach($collections as $id => $name)<option value="{{ $id }}" @selected((string) old('collection_id', $product->collection_id) === (string) $id)>{{ $name }}</option>@endforeach</select></label>
    </div>
    <label>Barcode number (optional, only if the product has one)<input name="barcode" inputmode="numeric" maxlength="20" value="{{ old('barcode', $product->barcode) }}"></label>
    <label>Tags, with commas between them (optional)<input name="tags" maxlength="500" value="{{ old('tags', implode(', ', $product->tags ?? [])) }}"></label>
    <details @if($product->specs || $errors->has('specs.*')) open @endif><summary>Product details</summary>
        <p class="muted">Write only what your printer or supplier confirmed. Buyers see just the lines you fill in. “Brand” and “For whom” also become filters in the shop. Fill in “Limited edition” only if you really make no more than you write there, for example “50 pieces”.</p>
        @foreach(\App\Models\Product::SPECS as $key => $label)<label>{{ $label }}<input name="specs[{{ $key }}]" maxlength="300" value="{{ old('specs.'.$key, $product->specs[$key] ?? '') }}"></label>@endforeach
    </details>
    @endif
    <div data-file-upload data-url="{{ route('admin.shop.file') }}" data-chunk-bytes="{{ (int) config('media.audio_chunk_kb') * 1024 }}" data-max-bytes="{{ \App\Services\Shop\ProductFiles::maxBytes() }}">
        <label>Songs and digital products: the file buyers get (up to {{ intdiv(\App\Services\Shop\ProductFiles::maxBytes(), 1048576) }} MB; several files = one zip)<input type="file" accept="{{ collect(\App\Services\Shop\ProductFiles::TYPES)->map(fn ($t) => '.'.$t)->join(',') }}"></label>
        <input type="hidden" name="file_token" value="{{ old('file_token') }}">
        <progress max="100" value="0" hidden aria-label="Upload progress"></progress>
        <p data-status role="status" class="muted">{{ old('file_token') ? 'Your file is uploaded.' : ($product->file_name ? 'Now: '.$product->file_name.'. Choose a new file only to replace it.' : 'Only people who paid can download it.') }}</p>
    </div>
    <div data-file-upload data-url="{{ route('admin.shop.file') }}" data-chunk-bytes="{{ (int) config('media.audio_chunk_kb') * 1024 }}" data-max-bytes="{{ \App\Services\Shop\ProductFiles::MAX_SAMPLE_BYTES }}">
        <label>Songs: a short sample everyone can hear before buying (MP3 or M4A, up to 2 MB, optional)<input type="file" accept=".mp3,.m4a"></label>
        <input type="hidden" name="sample_token" value="{{ old('sample_token') }}">
        <progress max="100" value="0" hidden aria-label="Upload progress"></progress>
        <p data-status role="status" class="muted">{{ old('sample_token') ? 'Your sample is uploaded.' : ($product->sample_path ? 'This song has a sample. Choose a new one only to replace it.' : 'Cut 30 seconds of the song. Do not upload the whole song here.') }}</p>
        @if($product->sample_path)<label class="check"><input type="checkbox" name="remove_sample" value="1"> Take the sample away</label>@endif
    </div>
    <input type="hidden" name="sizes_were" value="{{ old('sizes_were', $sizes) }}"><input type="hidden" name="stock_was" value="{{ old('stock_was', $product->stock) }}">
    <div class="field-pair">
        <label>T-shirts: sizes, one on each line. Add how many you have after a colon<textarea name="sizes" rows="5" maxlength="1000" placeholder="S: 10&#10;M: 10&#10;L">{{ old('sizes', $sizes) }}</textarea></label>
        <label>No sizes? How many you have (empty = no limit)<input type="number" name="stock" min="0" max="1000000" value="{{ old('stock', $product->stock) }}"></label>
    </div>
    <label>T-shirts: size guide, one size on each line: width across the chest x length, in centimetres (optional; the page adds inches)<textarea name="size_guide" rows="4" maxlength="2000" placeholder="M: 52 x 72&#10;L: 55 x 74">{{ old('size_guide', $guide) }}</textarea></label>
    <label>Sell it on another site instead (optional link; then buyers pay there, not here)<input type="url" name="buy_url" maxlength="2048" placeholder="https://" value="{{ old('buy_url', $product->buy_url) }}"></label>
    <label>Order in the shop (lower numbers first)<input type="number" name="position" min="0" max="9999" value="{{ old('position', $product->position ?? 0) }}"></label>
    @if(\App\Services\Shop\Catalogue::ready())
    <input type="hidden" name="plan" value="1">
    @if(($choices ?? null) !== null && $choices->isNotEmpty())
    @php($with = array_map('intval', (array) old('related', old('plan') ? [] : $product->related ?? [])))
    <details @if($with || $errors->has('related')) open @endif><summary>Goes well with (up to {{ \App\Services\Shop\Catalogue::MOST_RELATED }}; the page shows the first 4)</summary>
        <fieldset class="checks"><legend>These stand under the product, before the ones the site picks</legend>
            @foreach($choices->sortBy(fn ($name, $id) => ($place = array_search($id, $with, true)) === false ? 99 : $place) as $id => $name)<label class="check"><input type="checkbox" name="related[]" value="{{ $id }}" @checked(in_array($id, $with, true))> {{ $name }}</label>@endforeach
        </fieldset></details>
    @endif
    @php($wants = (array) old('wants', old('plan') ? [] : $product->wants ?? []))
    <fieldset class="checks"><legend>Keep it hidden until these pictures are there (optional)</legend>
        @foreach(\App\Models\Product::VIEWS as $view => $label)<label class="check"><input type="checkbox" name="wants[]" value="{{ $view }}" @checked(in_array($view, $wants, true))> {{ $label }}</label>@endforeach
    </fieldset>
    @endif
    <input type="hidden" name="published" value="0">
    @if($catalogue && $product->exists)<input type="hidden" name="published_was" value="{{ old('published_was', $product->published ? '1' : '0') }}"><input type="hidden" name="publish_at_was" value="{{ old('publish_at_was', $product->publish_at?->format('Y-m-d\TH:i')) }}">@endif
    <label class="check"><input type="checkbox" name="published" value="1" @checked(old('published', $product->published))> Show it in the shop</label>
    @if($catalogue)<label>Or let it appear by itself at this time (UTC, optional)<input type="datetime-local" name="publish_at" value="{{ old('publish_at', $product->publish_at?->format('Y-m-d\TH:i')) }}"></label>@endif
    <button class="primary">Save</button>
</form>
@if($product->exists && ! $product->archived_at && $product->type === \App\Enums\ProductType::Clothing && \App\Support\Tables::ready('designs'))
    <div class="panel"><p>{{ $product->studio ? 'Customers can design this T-shirt themselves.' : 'Let customers put their own text and pictures on this T-shirt. You need the print sizes from your printer.' }}</p><a class="button" href="{{ route('admin.shop.studio', $product) }}">Design studio</a></div>
@endif
@isset($movements)
<div class="panel table-scroll">
    <h2>In stock</h2>
    <table><thead><tr><th scope="col">Size</th><th scope="col">Code</th><th scope="col">Left</th></tr></thead><tbody>
        @foreach($variants as $v)<tr><td>{{ $v->option === '' ? 'One size' : $v->option }}</td><td>{{ $v->sku ?? 'No code yet' }}</td><td>{{ $v->stock ?? 'No limit' }}</td></tr>@endforeach
    </tbody></table>
</div>
@if(\App\Services\Shop\Stock::hasBook() && $product->isPosted())<div class="panel"><p>Damaged ones, counting, barcodes, preorders and when to warn you:</p><a class="button" href="{{ route('admin.shop.stock.product', $product) }}">Stock of this product</a></div>@endif
@if(\App\Services\Shop\Files\Versions::ready() && $product->exists && ! $product->isPosted())<div class="panel"><p>New versions, how often buyers can download it, a licence and a preview:</p><a class="button" href="{{ route('admin.shop.files', $product) }}">File and versions</a></div>@endif
@if(\App\Services\Shop\Shipping\Parcels::ready() && $product->isPosted())<div class="panel"><p>Weight, size and what customs ask in other countries:</p><a class="button" href="{{ route('admin.shop.parcel.product', $product) }}">Parcel and customs</a></div>@endif
@if(\App\Models\ProductLabel::ready() && $product->isPosted())<div class="panel"><p>Size table, fibres, washing, who made it, safety, reduced prices, and where you send it:</p><a class="button" href="{{ route('admin.shop.label', $product) }}">Labels and safety</a></div>@endif
<details class="panel table-scroll"><summary>Stock history</summary>
    <table><thead><tr><th scope="col">When</th><th scope="col">Size</th><th scope="col">What happened</th><th scope="col">Left</th></tr></thead><tbody>
        @forelse($movements as $m)<tr><td>{{ $m->created_at->format('j M Y, H:i') }}</td><td>{{ $m->option ?? 'One size' }}</td><td>{{ $m->label() }}</td><td>{{ $m->numbers() }}</td></tr>@empty<tr><td colspan="4">Nothing yet.</td></tr>@endforelse
    </tbody></table>
</details>
@endisset
@if(($changes ?? null) !== null && $changes->isNotEmpty())
<details class="panel table-scroll"><summary>Changes</summary>
    <table><thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">What</th></tr></thead><tbody>
        @foreach($changes as $change)<tr><td>{{ $change->created_at->format('j M Y, H:i') }}</td><td>{{ $change->user?->name ?? 'The site' }}</td><td>{{ implode('; ', $change->lines()) }}</td></tr>@endforeach
    </tbody></table>
</details>
@endif
@if($product->exists && $catalogue && ! $product->archived_at)
    <div class="panel"><p>Start a new product from this one, or put this one away. An archived product keeps its history and can come back.</p>
        <form method="post" action="{{ route('admin.shop.copy', $product) }}">@csrf<button>Make a copy</button></form>
        <form method="post" action="{{ route('admin.shop.archive', $product) }}">@csrf<button>Archive</button></form></div>
@endif
@if($product->exists)
    <form class="panel" method="post" action="{{ route('admin.shop.destroy', $product) }}">@csrf @method('DELETE')<p>Deleting removes the product and its page for good. To take it away for a while, untick “Show it in the shop” instead.</p><button>Delete product</button></form>
@endif
@endsection
