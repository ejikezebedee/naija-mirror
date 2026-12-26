@extends('layouts.admin')
@section('title', $list->name)
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.wholesale') }}">Companies</a></div><h1>{{ $list->name }}</h1><p>{{ $list->companies->isEmpty() ? 'No company pays these prices yet.' : 'For '.$list->companies->pluck('name')->join(', ', ' and ').'.' }}</p></div></div>
<div class="panel table-scroll"><h2>Prices</h2><table><thead><tr><th scope="col">Product</th><th scope="col">From</th><th scope="col">One piece costs</th><th scope="col">In your shop</th><th scope="col"><span class="sr">Delete</span></th></tr></thead><tbody>
@forelse($list->lines as $line)<tr><td>{{ $line->product->name }}@unless($products->has($line->product_id))<br><span class="muted">Not on show, so nobody can order it</span>@endunless</td><td>{{ $line->from_quantity }} {{ $line->from_quantity === 1 ? 'piece' : 'pieces' }}</td><td>{{ \App\Support\Money::label($line->unit_minor, $line->currency) }}</td>
<td>{{ ($shop = $line->product->priceIn($line->currency)) === null ? '—' : \App\Support\Money::label($shop, $line->currency) }}</td>
<td><form method="post" action="{{ route('admin.shop.price-list.drop', [$list, $line->id]) }}">@csrf @method('DELETE')<button aria-label="Delete the price of {{ $line->product->name }} from {{ $line->from_quantity }}">Delete</button></form></td></tr>
@empty<tr><td colspan="5">No prices yet.</td></tr>@endforelse
</tbody></table></div>
<form class="panel" method="post" action="{{ route('admin.shop.price-list.price', $list) }}">@csrf <h2>Add or change a price</h2>
<label>Product<select name="product" required><option value="">Choose</option>@foreach($products as $id => $name)<option value="{{ $id }}" @selected((int) old('product') === $id)>{{ $name }}</option>@endforeach</select></label>
<label>From how many pieces, all sizes together<input type="number" name="from_quantity" min="1" max="10000" required value="{{ old('from_quantity') }}"></label>
<label>Currency<select name="currency" required>@foreach(\App\Support\Money::WORLD as $code => $name)<option value="{{ $code }}" @selected(old('currency') === $code)>{{ $name }}</option>@endforeach</select></label>
<label>Price of one piece<input type="text" inputmode="decimal" name="price" required maxlength="20" autocomplete="off" value="{{ old('price') }}"></label>
<button class="primary">Save</button><p class="muted">The lowest number of pieces is the fewest a company can order. Add the same product again with a higher number for a price for more pieces. The same number again changes its price.</p></form>
<form class="panel" method="post" action="{{ route('admin.shop.price-list.update', $list) }}">@csrf @method('PUT')<h2>Name and smallest order</h2>
<label>Name, only for you<input name="name" required maxlength="80" value="{{ old('name', $list->name) }}"></label>
<p>The smallest order, without delivery. Empty: no limit.</p>
@include('admin.shop.money-boxes', ['name' => 'least', 'at' => 'least', 'prices' => $list->least ?? []])
<button class="primary">Save</button></form>
<form class="panel" method="post" action="{{ route('admin.shop.price-list.destroy', $list) }}">@csrf @method('DELETE')<p>Deletes the list and its prices. Orders keep what they cost.</p><button>Delete this price list</button></form>
@endsection
