@extends('layouts.admin')
@section('title', 'The shop today')
@section('content')
@php($sum = fn (array $sums) => collect($sums)->map(fn (int $minor, string $code) => ($minor < 0 ? '−' : '').\App\Support\Money::label(abs($minor), $code))->join(' + '))
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Today</h1><p>{{ now('UTC')->format('l, j F Y') }}. Counted now from what is in the shop.</p></div>
    <nav class="filter" aria-label="Shop">@can('shop.orders')<a href="{{ route('admin.shop.orders') }}">Orders</a> @endcan @if(\App\Services\Shop\Stock::hasBook() && Gate::any(['shop.stock', 'shop.purchases']))<a href="{{ route('admin.shop.stock') }}">Stock</a> @endif @can('shop.manage')<a href="{{ route('admin.shop') }}">Products</a> <a href="{{ route('admin.shop.create') }}">Add a product</a> @endcan @if($sales !== null)<a href="{{ route('admin.shop.figures') }}">Figures</a>@endif</nav></div>
@if(array_filter($lines) === [])<div class="panel"><p>Nothing waits for you.</p></div>@endif
@foreach(['now' => 'Do this first', 'waits' => 'Waits for you', 'soon' => 'Coming up'] as $key => $title)@if($lines[$key] !== [])
<section class="panel" aria-labelledby="today-{{ $key }}"><h2 id="today-{{ $key }}">{{ $title }}</h2>
    <ul class="plain-list">@foreach($lines[$key] as $line)<li @class(['trend-down' => $line['late']])>@if($line['to'])<a href="{{ $line['to'] }}">{{ $line['text'] }}</a>@else{{ $line['text'] }}@endif</li>@endforeach</ul></section>
@endif @endforeach
@if($sales !== null)
<section class="panel" aria-labelledby="today-sales"><h2 id="today-sales">Sales</h2>
    <div class="metrics">@foreach($sales as $when => $t)<div class="metric"><span class="kicker">{{ $when }}</span><strong>{{ $t['orders'] === 0 ? 'Nothing sold yet'.($when === 'Today' ? ' today' : '') : $sum($t['sales']) }}</strong><small>{{ $t['orders'] === 0 ? '' : $t['orders'].' '.($t['orders'] === 1 ? 'order' : 'orders').'. ' }}@if($t['refunds'] !== [])Given back: {{ $sum($t['refunds']) }}.@endif</small></div>@endforeach</div>
    <p class="muted">With delivery, before money given back. Each currency is counted on its own. Practice payments do not count.</p></section>
@endif
@if($did !== null && $did->isNotEmpty())
<section class="panel table-scroll" aria-labelledby="today-did"><h2 id="today-did">What colleagues did</h2>
    <table><tbody>@foreach($did as $log)<tr><td>{{ $log->created_at?->format('j M, H:i') }}</td><td>{{ $log->user?->name ?? 'The site' }}</td><td>{{ ucfirst(str_replace('_', ' ', \Illuminate\Support\Str::after($log->event, 'shop.'))) }}</td><td>{{ $log->subject }}</td></tr>@endforeach</tbody></table>
    <p><a href="{{ route('admin.audit', ['event' => 'shop.']) }}">See everything</a></p></section>
@endif
@endsection
