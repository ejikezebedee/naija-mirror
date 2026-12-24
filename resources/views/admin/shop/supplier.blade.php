@extends('layouts.admin')
@section('title', $supplier->name)
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan / <a href="{{ route('admin.shop.suppliers') }}">Suppliers</a></div><h1>{{ $supplier->name }}</h1></div></div>
@include('admin.shop.stock-links')
<form class="panel" method="post" action="{{ route('admin.shop.suppliers.update', $supplier) }}">@csrf @method('PUT')
@include('admin.shop.supplier-fields')
    <label class="check"><input type="checkbox" name="archived" value="1" @checked(old('archived', $supplier->archived_at !== null))> I do not buy from them now</label>
    <button class="primary">Save</button></form>
<div class="panel table-scroll"><h2>What they have for you</h2>
    <p>Only what you write here. The site does not ask them.</p>
    <table><thead><tr><th scope="col">Your product</th><th scope="col">Their code</th><th scope="col">They have</th><th scope="col">Written down</th><th scope="col"><span class="sr">Remove</span></th></tr></thead><tbody>
    @forelse($products as $l)@php($label = $l->product?->name.($l->option === '' ? '' : ', '.$l->option))<tr><td>{{ $label }}</td><td>{{ $l->code }}</td><td>{{ $l->available }}</td><td>{{ $l->checked_at?->format('j M Y') }}</td><td><form method="post" action="{{ route('admin.shop.suppliers.forget', [$supplier, $l->id]) }}">@csrf @method('DELETE')<button aria-label="Remove {{ $label }}">Remove</button></form></td></tr>@empty<tr><td colspan="5">Nothing yet.</td></tr>@endforelse
    </tbody></table>
    <form method="post" action="{{ route('admin.shop.suppliers.product', $supplier) }}">@csrf
        <div class="field-pair"><label>Your product<select name="item" required><option value="">Choose</option>@foreach($rows as $r)@php($key = $r['product']->id.'|'.$r['option'])<option value="{{ $key }}" @selected(old('item') === $key)>{{ $r['product']->name }}{{ $r['option'] === '' ? '' : ', '.$r['option'] }}</option>@endforeach</select></label>
        <label>Their code (optional)<input name="code" maxlength="80" value="{{ old('code') }}"></label>
        <label>How many they have (optional)<input type="number" name="available" min="0" inputmode="numeric" value="{{ old('available') }}"></label></div><button>Save</button></form>
</div>
@if($purchases->isNotEmpty())<div class="panel"><h2>Purchases</h2><ul class="plain-list">@foreach($purchases as $p)<li><a href="{{ route('admin.shop.purchases.show', $p) }}">{{ $p->number() }}</a>, {{ $p->created_at->format('j M Y') }}: {{ \App\Models\Purchase::STATUSES[$p->status] }}</li>@endforeach</ul></div>@endif
@endsection
