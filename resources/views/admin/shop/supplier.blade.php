@extends('layouts.admin')
@section('title', $supplier->name)
@section('content')
@php($more = isset($record))
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan / <a href="{{ route('admin.shop.suppliers') }}">Suppliers</a></div><h1>{{ $supplier->name }}</h1></div></div>
@include('admin.shop.stock-links')
<form class="panel" method="post" action="{{ route('admin.shop.suppliers.update', $supplier) }}">@csrf @method('PUT')
@include('admin.shop.supplier-fields')
@if($more)@include('admin.shop.supplier-more')@endif
    <label class="check"><input type="checkbox" name="archived" value="1" @checked(old('archived', $supplier->archived_at !== null))> I do not buy from them now</label>
    <button class="primary">Save</button></form>
<div class="panel table-scroll"><h2>What they have for you</h2>
    <p>Only what you write here. The site does not ask them.</p>
    <table><thead><tr><th scope="col">Your product</th><th scope="col">Their code</th><th scope="col">They have</th><th scope="col">Written down</th>@if($more)<th scope="col">One costs</th><th scope="col">At least</th><th scope="col">Ask them</th>@endif<th scope="col"><span class="sr">Remove</span></th></tr></thead><tbody>
    @forelse($products as $l)@php($label = $l->product?->name.($l->option === '' ? '' : ', '.$l->option))<tr><td>{{ $label }}</td><td>{{ $l->code }}</td><td>{{ $l->available }}</td><td>{{ $l->checked_at?->format('j M Y') }}</td>@if($more)<td>{{ $l->cost_minor === null ? '' : \App\Support\Money::label($l->cost_minor, $l->currency) }}</td><td>{{ $l->min_quantity }}</td><td>{{ $l->turn === null ? '' : ($l->turn === 1 ? 'first' : 'as number '.$l->turn) }}</td>@endif<td><form method="post" action="{{ route('admin.shop.suppliers.forget', [$supplier, $l->id]) }}">@csrf @method('DELETE')<button aria-label="Remove {{ $label }}">Remove</button></form></td></tr>@empty<tr><td colspan="8">Nothing yet.</td></tr>@endforelse
    </tbody></table>
    <form method="post" action="{{ route('admin.shop.suppliers.product', $supplier) }}">@csrf
        <div class="field-pair"><label>Your product<select name="item" required><option value="">Choose</option>@foreach($rows as $r)@php($key = $r['product']->id.'|'.$r['option'])<option value="{{ $key }}" @selected(old('item') === $key)>{{ $r['product']->name }}{{ $r['option'] === '' ? '' : ', '.$r['option'] }}</option>@endforeach</select></label>
        <label>Their code (optional)<input name="code" maxlength="80" value="{{ old('code') }}"></label>
        <label>How many they have (optional)<input type="number" name="available" min="0" inputmode="numeric" value="{{ old('available') }}"></label>
        @if($more)<label>What one costs you (optional)<input name="cost" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('cost') }}"></label>
        <label>Currency of the cost<select name="currency">@foreach(\App\Support\Money::CURRENCIES as $code => $sign)<option @selected(old('currency') === $code)>{{ $code }}</option>@endforeach</select></label>
        <label>Fewest pieces they take (optional)<input type="number" name="min_quantity" min="1" inputmode="numeric" value="{{ old('min_quantity') }}"></label>
        <label>Ask them as number (1 is first, optional)<input type="number" name="turn" min="1" max="99" inputmode="numeric" value="{{ old('turn') }}"></label>@endif</div><button>Save</button></form>
</div>
@if($purchases->isNotEmpty())<div class="panel"><h2>Purchases</h2><ul class="plain-list">@foreach($purchases as $p)<li><a href="{{ route('admin.shop.purchases.show', $p) }}">{{ $p->number() }}</a>, {{ $p->created_at->format('j M Y') }}: {{ \App\Models\Purchase::STATUSES[$p->status] }}</li>@endforeach</ul></div>@endif
@if($more)@include('admin.shop.supplier-panels')@endif
@endsection
