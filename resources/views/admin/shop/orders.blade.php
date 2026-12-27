@extends('layouts.admin')
@section('title', 'Shop orders')
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Orders</h1>
    @can('shop.money')<p>Sold this month, before refunds: {{ $month->isEmpty() ? 'nothing yet' : $month->map(fn ($total, $code) => \App\Support\Money::label((int) $total, $code))->join(', ', ' and ') }}.</p>@endcan</div></div>
@if(\App\Services\Shop\Returns\Returns::ready())@include('admin.shop.care-links')@endif
<form method="post" action="{{ route('admin.shop.orders.find') }}" class="inline-form" role="search" aria-label="Orders">@csrf<label>Find an order<input name="find" maxlength="255" value="{{ $find }}" placeholder="{{ auth()->user()->canAccess('shop.customers') ? 'Order number or email' : 'Order number' }}"></label><button>Find</button></form>
<p>@if(\App\Support\ShopSwitch::Today->isOn())<a href="{{ route('admin.shop.today') }}">Today</a> @endif @if(\App\Services\Shop\Stock::hasBook() && Gate::any(['shop.stock', 'shop.purchases']))<a href="{{ route('admin.shop.stock') }}">Stock</a> @endif @if(\App\Services\Shop\Suppliers\Supply::isOn())@can('shop.purchases')<a href="{{ route('admin.shop.supplier-orders') }}">Supplier orders</a> @endcan @can('shop.production')<a href="{{ route('admin.shop.production') }}">Production</a> @endcan @endif @can('shop.money')<a href="{{ route('admin.shop.figures') }}">Shop figures</a> @if(\App\Services\Shop\Payments\Attempts::ready())@php($look = \App\Http\Controllers\Admin\ShopPaymentController::waiting())<a href="{{ route('admin.shop.payments') }}">Payments{{ $look ? ' ('.$look.' to look at)' : '' }}</a> @endif @endcan
@if($toSend)<a href="{{ route('admin.shop.orders') }}">Show all orders</a>@else<a href="{{ route('admin.shop.orders', ['show' => 'to-send']) }}">Show only parcels to send ({{ $waiting }})</a>@endif @if($held > 0)<a href="{{ route('admin.shop.orders', ['show' => 'held']) }}">On hold ({{ $held }})</a>@endif @if($problems > 0)<a href="{{ route('admin.shop.orders', ['show' => 'problems']) }}">Problems with a parcel ({{ $problems }})</a>@endif</p>
<details class="panel" @if($list->query() !== []) open @endif><summary>Choose which orders to see</summary>
<form method="get" action="{{ route('admin.shop.orders') }}">
    <div class="order-filter">
        <label>State<select name="show"><option value="">All paid orders</option>@foreach(\App\Services\Shop\OrderDesk::SHOWS as $key => $name)@if($key !== 'held' || $desk)<option value="{{ $key }}" @selected($list->chosen['show'] === $key)>{{ $name }}</option>@endif @endforeach</select></label>
        <label>Product<select name="product"><option value="">All products</option>@foreach($products as $id => $name)<option value="{{ $id }}" @selected($list->chosen['product'] === $id)>{{ $name }}</option>@endforeach</select></label>
        @if($desk)
        <label>Tag<select name="tag"><option value="">All</option>@foreach($allTags as $tag)<option @selected($list->chosen['tag'] === $tag)>{{ $tag }}</option>@endforeach</select></label>
        <label>Colleague<select name="user"><option value="">All</option><option value="none" @selected($list->chosen['user'] === 'none')>Nobody yet</option>@foreach($people as $person)<option value="{{ $person->id }}" @selected($list->chosen['user'] === (string) $person->id)>{{ $person->name }}</option>@endforeach</select></label>
        @endif
        <label>From (day, UTC)<input type="date" name="from" value="{{ $list->chosen['from'] }}"></label>
        <label>To<input type="date" name="to" value="{{ $list->chosen['to'] }}"></label>
    </div>
    <button>Show</button> @if($list->query() !== [])<a href="{{ route('admin.shop.orders') }}">Show all orders</a>@endif
    @if($desk)<a href="{{ route('admin.shop.orders.csv', $list->query()) }}">Download these as a table</a>@endif
</form>
</details>
@if($desk && $orders->isNotEmpty())<form id="together" method="post" action="{{ route('admin.shop.orders.together') }}">@csrf</form>@endif
<div class="panel table-scroll">
    <table>
        <thead><tr>@if($desk)<th scope="col">Tick</th>@endif<th scope="col">Order</th><th scope="col">When</th><th scope="col">What</th>@can('shop.money')<th scope="col">Paid</th>@endcan<th scope="col">Status</th></tr></thead>
        <tbody>
        @forelse($orders as $o)
            <tr>@if($desk)<td>@if($o->status !== 'pending')<input type="checkbox" form="together" name="orders[]" value="{{ $o->id }}" aria-label="Order {{ $o->number() }}">@endif</td>@endif<td><a href="{{ route('admin.shop.order', $o) }}">{{ $o->number() }}</a></td><td>{{ ($o->paid_at ?? $o->created_at)->format('j M Y, H:i') }}</td><td>{{ $o->items->map->label()->join('; ') }}</td>
                @can('shop.money')<td>{{ $o->total() }}{{ $o->provider === 'practice' ? ' (practice, no money)' : '' }}</td>@endcan<td>{{ $o->statusLabel() }}{{ $desk && $o->held_at ? ' · On hold' : '' }}{{ $o->oversold ? ' · Not enough left' : '' }}{{ $o->points_short ? ' · Points used twice' : '' }}@if($desk && ($o->assigned_to || $tags->has($o->id)))<br><span class="muted">{{ collect([$people->get($o->assigned_to)?->name, ...$tags->get($o->id, [])])->filter()->join(' · ') }}</span>@endif</td></tr>
        @empty
            <tr><td colspan="6">{{ $find !== '' ? 'No paid order found.' : ($toSend ? 'No parcels to send.' : ($list->query() !== [] ? 'No order like that.' : 'No orders yet.')) }}</td></tr>
        @endforelse
        </tbody>
    </table>
    @unless(str_contains($find, '@')){{ $orders->links() }}@endunless
</div>
@if($desk && $orders->isNotEmpty())
<div class="panel">
    <h2>For all ticked orders</h2>
    <p class="muted">Nothing is sent, paid back or ordered here, and no buyer gets an email.</p>
    <p><button form="together" name="do" value="pick" class="primary">Packing list for all of them</button></p>
    @if(Gate::any(\App\Services\Shop\OrderDesk::WORK))<div class="order-filter">
        <label>Tag<input form="together" name="tag" maxlength="40" list="order-tags"></label><datalist id="order-tags">@foreach($allTags as $tag)<option value="{{ $tag }}"></option>@endforeach</datalist>
        <p><button form="together" name="do" value="tag">Add the tag</button> <button form="together" name="do" value="untag">Take the tag away</button></p>
        <label>Colleague<select form="together" name="user"><option value="">Nobody</option>@foreach($people as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach</select></label>
        <p><button form="together" name="do" value="assign">Give them to this colleague</button></p>
        @can('shop.send')
        <label>Why they wait<select form="together" name="reason">@foreach(\App\Services\Shop\OrderDesk::REASONS as $key => $why)<option value="{{ $key }}">{{ $why }}</option>@endforeach</select></label>
        <p><button form="together" name="do" value="hold">Put on hold</button> <button form="together" name="do" value="release">End the hold</button></p>
        @endcan
    </div>@endif
</div>
@endif
@endsection
