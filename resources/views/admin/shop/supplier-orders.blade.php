@extends('layouts.admin')
@section('title', 'Supplier orders')
@section('content')
@php($money = \App\Support\Money::class)
@php($statuses = \App\Models\SupplierOrder::STATUSES)
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Supplier orders</h1>
    <p>What suppliers make or send for your customers. Nothing goes out by itself: you approve each order, and you send it. What you buy for your own stock is under Purchases.</p></div></div>
@include('admin.shop.stock-links')
@if($refunded->isNotEmpty())<div class="notice">The customer’s order was refunded, but the supplier order is still open: @foreach($refunded as $r)<a href="{{ route('admin.shop.supplier-orders.show', $r) }}">{{ $r->number() }}, {{ $r->supplier->name }}</a>{{ $loop->last ? '.' : ', ' }}@endforeach</div>@endif
@if($waiting->isNotEmpty() && Gate::allows('shop.orders'))
<div class="panel"><h2>Nobody makes these yet</h2><p>Paid orders with a customer’s own design.</p>
    <ul class="plain-list">@foreach($waiting as $w)<li><a href="{{ route('admin.shop.order.supply', $w) }}">{{ $w->number() }}</a>, paid {{ $w->paid_at?->format('j M Y') }}: {{ $w->items->map->label()->join('; ') }}</li>@endforeach</ul></div>
@endif
@if($toPay !== [])<p>Approved and not paid yet: <strong>{{ collect($toPay)->map(fn ($minor, $code) => $money::label($minor, $code))->join(' + ') }}</strong></p>@endif
<nav class="filter" aria-label="Which orders"><a href="{{ route('admin.shop.supplier-orders') }}" @if($show === null) aria-current="page" class="pill" @endif>All</a>
@if($late)<a href="{{ route('admin.shop.supplier-orders', ['show' => 'late']) }}" @if($show === 'late') aria-current="page" class="pill" @endif>Late ({{ $late }})</a>@endif
@foreach($statuses as $key => $name)@if($counts[$key] ?? 0)<a href="{{ route('admin.shop.supplier-orders', ['show' => $key]) }}" @if($show === $key) aria-current="page" class="pill" @endif>{{ $name }} ({{ $counts[$key] }})</a> @endif @endforeach</nav>
<div class="panel table-scroll"><table><thead><tr><th scope="col">Number</th><th scope="col">Supplier</th><th scope="col">For order</th><th scope="col">What</th><th scope="col">Costs you</th><th scope="col">State</th></tr></thead><tbody>
    @forelse($orders as $o)<tr><td><a href="{{ route('admin.shop.supplier-orders.show', $o) }}">{{ $o->number() }}</a></td><td>{{ $o->supplier->name }}</td><td>@can('shop.orders')<a href="{{ route('admin.shop.order.supply', $o->order_id) }}">{{ $o->order->number() }}</a>@else{{ $o->order->number() }}@endcan</td><td>{{ $o->lines->map(fn ($l) => $l->quantity.' × '.$l->label())->join('; ') }}</td>
        <td>{{ $money::label($o->costs(), $o->currency) }}@if($o->lacksCosts())<br><span class="muted">not all written down</span>@endif</td><td>{{ $statuses[$o->status] }}@if($o->isLate())<br><strong>Late</strong>@endif @if($o->problem_at && ! $o->problem_solved_at)<br><strong>Problem</strong>@endif</td></tr>
    @empty<tr><td colspan="6">None. Open a paid order and choose “Choose suppliers and make production jobs”.</td></tr>@endforelse
</tbody></table>{{ $orders->links() }}</div>
@can('shop.settings')
@php($limits = (array) \App\Models\Setting::get('shop.supply_limit', []))
<form class="panel" method="post" action="{{ route('admin.shop.supplier-orders.settings') }}">@csrf @method('PUT')<h2>Your rules</h2>
    <fieldset class="supply-line"><legend>Up to how much others may approve without you (optional)</legend><p>It counts all supplier orders for one customer’s order together. Above it only an owner or administrator approves. Leave it empty and only an owner or administrator approves, whatever it costs.</p>
    <div class="field-pair">@foreach($money::CURRENCIES as $code => $sign)<label>{{ $code }}<input name="limit[{{ $code }}]" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('limit.'.$code, isset($limits[$code]) ? \App\Support\Csv::money((int) $limits[$code]) : '') }}"></label>@endforeach</div></fieldset>
    <label>Where suppliers send what comes to you first (optional)<textarea name="address" rows="4" maxlength="500">{{ old('address', \App\Services\Shop\Suppliers\Supply::address()) }}</textarea></label>
    <button class="primary">Save</button></form>
@endcan
@endsection
