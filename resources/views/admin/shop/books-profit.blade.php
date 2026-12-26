@extends('layouts.admin')
@section('title', 'Profit')
@section('content')
@php($M = \App\Support\Money::class)
@php($percent = fn (?int $of) => $of === null ? 'Not known' : ($of < 0 ? '−' : '').rtrim(rtrim(intdiv(abs($of), 100).'.'.str_pad((string) (abs($of) % 100), 2, '0', STR_PAD_LEFT), '0'), '.').'%')
@php($typed = fn (mixed $of) => $of === null ? '' : rtrim(rtrim(intdiv((int) $of, 100).'.'.str_pad((string) ((int) $of % 100), 2, '0', STR_PAD_LEFT), '0'), '.'))
@php($each = fn (array $by, string $key) => collect($by)->map(fn (array $of, string $code) => $M::signed($of[$key], $code))->join(', '))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.books') }}">Books</a></div><h1>Profit</h1><p>What is left of each product and each order paid {{ $from->format('j F Y') }} to {{ $to->format('j F Y') }}. A cost in another currency than the sale is shown beside it and never taken off, so no percentage is given then.</p></div></div>
@include('admin.shop.books-links')
@if($warnings !== [])<section class="panel" aria-labelledby="profit-low"><h2 id="profit-low">Products that earn too little</h2>@include('admin.shop.books-warnings')</section>@endif
<div class="panel table-scroll" tabindex="0" role="group" aria-label="Products"><table><caption>Products, without delivery. Discounts, tax, refunds and fees are shared out by what each product brought.</caption><thead><tr><th scope="col">Product</th><th scope="col">Pieces</th><th scope="col">Net sales</th><th scope="col">What they cost</th><th scope="col">Fees and commissions</th><th scope="col">Advertising</th><th scope="col">Left</th><th scope="col">Of net sales</th></tr></thead><tbody>
@forelse($products as $p)<tr><th scope="row">{{ $p['name'] }}</th><td>{{ array_sum(array_column($p['by'], 'pieces')) }}</td><td>{{ $each($p['by'], 'net') }}</td><td>{{ $each($p['by'], 'goods') }}@if($p['unknown'])<br><span class="muted">{{ $p['unknown'] }} {{ $p['unknown'] === 1 ? 'piece' : 'pieces' }} not known</span>@endif</td><td>{{ $each($p['by'], 'selling') }}@if($p['open'])<br><span class="muted">some fees not known, or a bank’s question open</span>@endif</td><td>{{ $each($p['by'], 'advertising') }}</td>
    <td>@if($p['unknown'] || $p['open'])Not known @else{{ $each($p['by'], 'left') }}@endif</td><td>{{ $percent($p['margin']) }}</td></tr>
@empty<tr><td colspan="8">Nothing sold on these days.</td></tr>@endforelse
</tbody></table></div>
<div class="panel table-scroll" tabindex="0" role="group" aria-label="Orders"><table><caption>Orders, with delivery{{ count($orders) === 100 ? ' (the newest 100)' : '' }}</caption><thead><tr><th scope="col">Order</th><th scope="col">Paid</th><th scope="col">Net sales</th><th scope="col">Products</th><th scope="col">Fees, carrier and commissions</th><th scope="col">Left</th><th scope="col">Of net sales</th></tr></thead><tbody>
@forelse($orders as $row)<tr><th scope="row">@can('shop.orders')<a class="plain-link" href="{{ route('admin.shop.order', $row['order']) }}">{{ $row['order']->number() }}</a>@else{{ $row['order']->number() }}@endcan</th><td>{{ $row['order']->paid_at->format('j M Y') }}</td><td>{{ $each($row['by'], 'net') }}</td><td>{{ $each($row['by'], 'goods') }}</td><td>{{ $each($row['by'], 'selling') }}</td><td>@if($row['gap'])Not known @else{{ $each($row['by'], 'left') }}@endif</td><td>{{ $percent($row['margin']) }}</td></tr>
@empty<tr><td colspan="7">No orders on these days.</td></tr>@endforelse
</tbody></table></div>
@include('admin.shop.books-days', ['at' => 'admin.shop.books.profit'])
@if(\App\Services\Shop\Finance\Books::isOn())
@can('shop.books-write')
<form class="panel" method="post" action="{{ route('admin.shop.books.margins') }}">@csrf @method('PUT')<h2>Your lowest margin</h2>
    <p>The margin is the part of the net sales that is left, in percent. The site warns you here and on the product’s page when a product is under your number, and always when a product loses money. It never changes or suggests a price.</p>
    @unless(\App\Support\ShopSwitch::Margins->isOn())<p class="notice">The warnings are switched off on the Shop page.</p>@endunless
    <label>For every product, in percent (empty = warn only about a loss)<input name="lowest" inputmode="decimal" maxlength="6" autocomplete="off" value="{{ old('lowest', $typed($lowest)) }}"></label>
    @if($names->isNotEmpty())<details @if($own !== []) open @endif><summary>Another number for one product</summary>@foreach($names as $id => $name)<label>{{ $name }}<input name="products[{{ $id }}]" inputmode="decimal" maxlength="6" autocomplete="off" value="{{ old('products.'.$id, $typed($own[$id] ?? null)) }}"></label>@endforeach</details>@endif
    <button class="primary">Save</button></form>
@endcan
@endif
@endsection
