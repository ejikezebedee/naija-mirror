@extends('layouts.admin')
@section('title', 'Search')
@section('content')
<div class="admin-heading"><div><h1>{{ $q === '' ? 'Search' : 'Search for “'.$q.'”' }}</h1><p>Orders by their number or the buyer’s whole email, products by name or code, stories by title.</p></div></div>
@if($q !== '' && $orders->isEmpty() && $products->isEmpty() && $articles->isEmpty())<p>Nothing found.</p>@endif
@if($orders->isNotEmpty())
<section class="panel" aria-labelledby="found-orders"><h2 id="found-orders">Orders</h2><ul class="plain-list">
    @foreach($orders as $o)<li><a href="{{ route('admin.shop.order', $o) }}">{{ $o->number() }}</a>, {{ $o->created_at->format('j F Y') }}, {{ $o->statusLabel() }}</li>@endforeach
</ul></section>
@endif
@if($products->isNotEmpty())
<section class="panel" aria-labelledby="found-products"><h2 id="found-products">Products</h2><ul class="plain-list">
    @foreach($products as $p)<li><a href="{{ route('admin.shop.edit', $p) }}">{{ $p->name }}</a>@if($p->sku), {{ $p->sku }}@endif{{ $p->published ? '' : ', hidden' }}</li>@endforeach
</ul></section>
@endif
@if($articles->isNotEmpty())
<section class="panel" aria-labelledby="found-stories"><h2 id="found-stories">Stories</h2><ul class="plain-list">
    @foreach($articles as $a)<li><a href="{{ route('admin.edit', $a) }}">{{ $a->title }}</a></li>@endforeach
</ul></section>
@endif
@endsection
