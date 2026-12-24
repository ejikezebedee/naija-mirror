@extends('layouts.admin')
@section('title', 'Purchase '.$purchase->number())
@section('content')
@php($money = \App\Support\Money::class)
@php($costs = auth()->user()->canAccess('shop.purchases'))
@php($draft = $purchase->status === 'draft')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan / <a href="{{ route('admin.shop.purchases') }}">Purchases</a></div><h1>{{ $purchase->number() }}, {{ $purchase->supplier->name }}</h1>
    <p>{{ \App\Models\Purchase::STATUSES[$purchase->status] }}.{{ $purchase->ordered_at ? ' Ordered '.$purchase->ordered_at->format('j F Y').'.' : '' }}{{ $purchase->isOpen() && $purchase->expected_on ? ' Expected '.$purchase->expected_on->format('j F Y').'.' : '' }}</p></div></div>
@include('admin.shop.stock-links')
<div class="panel table-scroll"><h2>What you {{ $draft ? 'want to order' : 'ordered' }}</h2>
    <table><thead><tr><th scope="col">Product</th><th scope="col">Pieces</th>@if($costs)<th scope="col">One costs</th><th scope="col">Together</th>@endif @if($draft)@if($costs)<th scope="col"><span class="sr">Remove</span></th>@endif @else<th scope="col">Came</th><th scope="col">Damaged</th>@endif</tr></thead><tbody>
    @forelse($lines as $l)<tr><td>{{ $l->label() }}@if($l->sku)<br><span class="muted">{{ $l->sku }}</span>@endif</td><td>{{ $l->quantity }}</td>
        @if($costs)<td>{{ $l->unit_minor === null ? 'Not written down' : $money::label($l->unit_minor, $purchase->currency) }}</td><td>{{ $l->unit_minor === null ? '' : $money::label($l->unit_minor * $l->quantity, $purchase->currency) }}</td>@endif
        @if($draft)@if($costs)<td><form method="post" action="{{ route('admin.shop.purchases.unline', [$purchase, $l->id]) }}">@csrf @method('DELETE')<button aria-label="Remove {{ $l->label() }}">Remove</button></form></td>@endif @else<td>{{ $l->received }}</td><td>{{ $l->damaged ?: '' }}</td>@endif</tr>
    @empty<tr><td colspan="5">Nothing yet.</td></tr>@endforelse
    @if($costs && $lines->isNotEmpty())@if($purchase->delivery_minor !== null)<tr><td>Delivery</td><td></td><td></td><td>{{ $money::label($purchase->delivery_minor, $purchase->currency) }}</td></tr>@endif
        <tr><th scope="row">Total</th><td>{{ (int) $lines->sum('quantity') }}</td><td></td><td><strong>{{ $money::label((int) $lines->sum(fn ($l) => (int) $l->unit_minor * $l->quantity) + (int) $purchase->delivery_minor, $purchase->currency) }}</strong>@if($lines->contains(fn ($l) => $l->unit_minor === null))<br><span class="muted">without the costs that are not written down</span>@endif</td></tr>@endif
    </tbody></table>
    @if($costs && $purchase->note)<p>{{ $purchase->note }}</p>@endif
</div>
@if($draft && $costs)
<form class="panel" method="post" action="{{ route('admin.shop.purchases.line', $purchase) }}">@csrf<h2>Add a product</h2>
    <div class="field-pair"><label>Product<select name="item" required><option value="">Choose</option>@foreach($rows as $r)@php($key = $r['product']->id.'|'.$r['option'])<option value="{{ $key }}" @selected(old('item') === $key)>{{ $r['product']->name }}{{ $r['option'] === '' ? '' : ', '.$r['option'] }}</option>@endforeach</select></label>
    <label>How many<input type="number" name="quantity" required min="1" inputmode="numeric" value="{{ old('quantity') }}"></label>
    <label>What one costs, in {{ $purchase->currency }} (optional)<input name="unit" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('unit') }}"></label></div>
    <button>Add</button>
    <p class="muted">Only sizes with a number are here. Give a size a number on the product’s page first, 0 is fine.</p></form>
<div class="panel"><h2>Ordered it?</h2><p>Order and pay the supplier yourself. This site sends nothing to the supplier and moves no money.</p>
    <form method="post" action="{{ route('admin.shop.purchases.ordered', $purchase) }}">@csrf<button class="primary" @disabled($lines->isEmpty())>I have ordered this</button></form></div>
<details class="panel"><summary>Change the supplier, currency or note</summary><form method="post" action="{{ route('admin.shop.purchases.update', $purchase) }}">@csrf @method('PUT')
@include('admin.shop.purchase-fields')
    <button>Save</button></form>
    <form method="post" action="{{ route('admin.shop.purchases.destroy', $purchase) }}">@csrf @method('DELETE')<button>Delete this purchase</button></form></details>
@endif
@if($purchase->isOpen())
@can('shop.stock')
<form class="panel table-scroll" method="post" action="{{ route('admin.shop.purchases.receive', $purchase) }}" data-once>
    @csrf <input type="hidden" name="form" value="{{ old('form', (string) \Illuminate\Support\Str::uuid()) }}">
    <h2>Something came</h2><p>Count it, then write down what is good and what is damaged. Good pieces can be sold at once.</p>
    <table><thead><tr><th scope="col">Product</th><th scope="col">Still expected</th><th scope="col">Good</th><th scope="col">Damaged</th></tr></thead><tbody>
    @foreach($lines as $l)@if($l->open())<tr><td>{{ $l->label() }}</td><td>{{ $l->open() }}</td><td><input type="number" min="0" max="{{ $l->open() }}" inputmode="numeric" name="good[{{ $l->id }}]" value="{{ old('good.'.$l->id) }}" aria-label="Good: {{ $l->label() }}"></td><td><input type="number" min="0" max="{{ $l->open() }}" inputmode="numeric" name="damaged[{{ $l->id }}]" value="{{ old('damaged.'.$l->id) }}" aria-label="Damaged: {{ $l->label() }}"></td></tr>@endif @endforeach
    </tbody></table>
    <div class="field-pair">@if($places->isNotEmpty())<label>Where you put it<select name="place"><option value="">Main place</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected((string) old('place') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></label>@endif
        <label>Number of the batch or delivery (optional)<input name="lot" maxlength="60" value="{{ old('lot') }}"></label></div>
    <label>Note (optional)<input name="note" maxlength="300" value="{{ old('note') }}"></label>
    <button class="primary">Add it to the stock</button>
</form>
@endcan
@if($costs)<div class="panel"><p>Will the rest not come? Close the purchase, and nothing more is expected.</p><form method="post" action="{{ route('admin.shop.purchases.close', $purchase) }}">@csrf<button>Close it</button></form></div>@endif
@endif
@endsection
