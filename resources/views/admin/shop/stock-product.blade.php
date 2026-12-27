@extends('layouts.admin')
@section('title', 'Stock: '.$product->name)
@section('content')
@php($name = fn (string $option) => $option === '' ? 'One size' : $option)
@php($numbered = collect($rows)->filter(fn ($r) => $r['left'] !== null))
@php($chosen = old('option', $size))
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan / <a href="{{ route('admin.shop.stock') }}">Stock</a></div><h1>{{ $product->name }}</h1></div>@can('shop.manage')<a href="{{ route('admin.shop.edit', $product) }}">Change the product</a>@endcan</div>
@include('admin.shop.stock-links')
@if($product->archived_at)<div class="notice">This product is archived.</div>@endif
<div class="panel table-scroll">
    <table class="stock-table">
        <thead><tr><th scope="col">Size</th><th scope="col">Code</th><th scope="col">In stock</th><th scope="col">Kept for buyers paying now</th><th scope="col">Owed to buyers</th><th scope="col">Free to sell</th><th scope="col">People who want to hear when it is back</th><th scope="col">Sold, still to be sent</th><th scope="col">On its way</th><th scope="col">Damaged</th></tr></thead>
        <tbody>@forelse($rows as $r)<tr @if($size === $r['option']) class="stock-found" @endif><th scope="row">{{ $name($r['option']) }}</th><td>{{ $r['variant']->sku ?? 'No code yet' }}@if($r['variant']->barcode)<br><span class="muted">{{ $r['variant']->barcode }}</span>@endif</td><td>{{ $r['left'] ?? 'No limit' }}</td><td>{{ $r['held'] }}</td><td>{{ $r['owed'] }}</td><td>{{ $r['free'] ?? 'No limit' }}</td><td>{{ $wanted[$r['option']] ?? 0 }}</td><td>{{ $r['waiting'] }}</td><td>{{ $r['incoming'] }}</td><td>{{ $r['damaged'] }}</td></tr>@empty<tr><td colspan="10">Nothing to count here.</td></tr>@endforelse</tbody>
    </table>
</div>
@if($places->isNotEmpty() || $numbered->contains(fn ($r) => $r['variant']->shelf))
<div class="panel table-scroll"><h2>Where they are</h2>
    <table class="stock-table"><thead><tr><th scope="col">Size</th><th scope="col">Main place</th>@foreach($places as $p)<th scope="col">{{ $p->name }}</th>@endforeach</tr></thead>
    <tbody>@foreach($numbered as $r)<tr><th scope="row">{{ $name($r['option']) }}</th><td>{{ $r['left'] - collect($r['places'])->sum('quantity') }}@if($r['variant']->shelf)<br><span class="muted">{{ $r['variant']->shelf }}</span>@endif</td>
        @foreach($places as $p)@php($level = $r['places'][$p->id] ?? null)<td>{{ $level->quantity ?? 0 }}@if($level)@can('shop.stock')<form method="post" action="{{ route('admin.shop.stock.shelf', $level) }}" class="inline-form">@csrf @method('PUT')<input name="shelf" maxlength="60" value="{{ $level->shelf }}" placeholder="Shelf" aria-label="Shelf of {{ $name($r['option']) }} at {{ $p->name }}"><button>Save</button></form>@else<br><span class="muted">{{ $level->shelf }}</span>@endcan @endif</td>@endforeach</tr>@endforeach</tbody></table>
</div>
@endif
@if($numbered->isNotEmpty() && ! $product->archived_at)
@can('shop.stock')
<form class="panel" method="post" action="{{ route('admin.shop.stock.change', $product) }}" data-once>
    @csrf <input type="hidden" name="form" value="{{ old('form', (string) \Illuminate\Support\Str::uuid()) }}">
    <h2>Something changed</h2>
    <p>Sales and refunds are counted by themselves. For everything else, say here what happened.</p>
    <div class="field-pair">
        @if($numbered->count() > 1 || $numbered->first()['option'] !== '')<label>Size<select name="option" required><option value="">Choose</option>@foreach($numbered as $r)<option value="{{ $r['option'] }}" @selected($chosen === $r['option'])>{{ $r['option'] }}</option>@endforeach</select></label>@else<input type="hidden" name="option" value="">@endif
        <label>What happened<select name="kind" required><option value="">Choose</option>@foreach(\App\Services\Shop\StockBook::KINDS as $key => $kind)@if($key !== 'moved' || $places->isNotEmpty())<option value="{{ $key }}" @selected(old('kind') === $key)>{{ $kind[0] }}</option>@endif @endforeach</select></label>
        <label>How many<input type="number" name="quantity" required min="1" max="100000" inputmode="numeric" value="{{ old('quantity') }}"></label>
        @if($places->isNotEmpty())<label>Where<select name="place"><option value="">Main place</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected((string) old('place') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></label>
        <label>Moved to (only for “Moved to another place”)<select name="to_place"><option value="">Main place</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected((string) old('to_place') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></label>@endif
    </div>
    <label>Note (optional)<input name="note" maxlength="300" value="{{ old('note') }}"></label>
    <button class="primary">Write it down</button>
</form>
@endcan
@endif
@if(! $product->archived_at)
@can('shop.manage')
@php($later = $product->later ?? [])
<form class="panel" method="post" action="{{ route('admin.shop.stock.settings', $product) }}">
    @csrf @method('PUT')
    <h2>Settings</h2>
    <label>Tell me when a size has this many left, or fewer (empty = never)<input type="number" name="low_at" min="0" max="60000" inputmode="numeric" value="{{ old('low_at', $product->low_at) }}"></label>
    <details class="stock-codes" @if($errors->has('barcode.*') || $errors->has('shelf.*')) open @endif><summary>Barcodes and shelves</summary>
    @foreach($rows as $r)
    @php($key = $r['variant']->id)
    <fieldset class="field-pair stock-size"><legend>{{ $name($r['option']) }}</legend>
        <label>Barcode (optional)<input name="barcode[{{ $key }}]" inputmode="numeric" maxlength="20" autocomplete="off" value="{{ old('barcode.'.$key, $r['variant']->barcode) }}"></label>
        <label>Shelf at the main place (optional)<input name="shelf[{{ $key }}]" maxlength="60" value="{{ old('shelf.'.$key, $r['variant']->shelf) }}"></label></fieldset>
    @endforeach
    </details>
    <fieldset class="stock-later"><legend>When none is left</legend>
        <label>What buyers can do<select name="later_kind"><option value="">Nothing: it is sold out</option>@foreach(['preorder' => 'Preorder: it is new, and not made yet', 'backorder' => 'Buy it now, and get it later'] as $key => $text)<option value="{{ $key }}" @selected(old('later_kind', $later['kind'] ?? '') === $key)>{{ $text }}</option>@endforeach</select></label>
        <label>What buyers read about when it comes, in your words<input name="later_note" maxlength="250" value="{{ old('later_note', $later['note'] ?? '') }}"></label>
        <label>How many of each size you will sell before they are here<input type="number" name="later_most" min="1" max="60000" inputmode="numeric" value="{{ old('later_most', $later['most'] ?? '') }}"></label>
        <p class="muted">Buyers pay the whole price at once. Promise only what your supplier promised you.</p>
        @unless(\App\Support\ShopSwitch::Later->isOn())<p class="notice">“{{ \App\Support\ShopSwitch::Later->label() }}” is switched off on the Shop page, so this does nothing now.</p>@endunless
    </fieldset>
    <button class="primary">Save</button>
</form>
@endcan
@endif
<div class="panel table-scroll"><h2>History</h2>
    <table><thead><tr><th scope="col">When</th><th scope="col">Size</th><th scope="col">What happened</th><th scope="col">Number</th><th scope="col">Who</th></tr></thead><tbody>
        @forelse($movements as $m)<tr><td>{{ $m->created_at->format('j M Y, H:i') }}</td><td>{{ $m->option ?: 'One size' }}</td><td>{{ $m->label() }}@if($m->place_id || $m->to_place_id)<br><span class="muted">{{ $m->spot($names) }}</span>@endif @if($m->lot)<br><span class="muted">Delivery {{ $m->lot }}</span>@endif @if($m->note)<br><span class="muted">{{ $m->note }}</span>@endif @if($m->order)@can('shop.orders')<br><a href="{{ route('admin.shop.order', $m->order) }}">Order {{ $m->order->number() }}</a>@endcan @endif</td><td>{{ $m->numbers() }}</td><td>{{ $m->user?->name ?? 'The site' }}</td></tr>@empty<tr><td colspan="5">Nothing yet.</td></tr>@endforelse
    </tbody></table>
    {{ $movements->links() }}
</div>
@endsection
