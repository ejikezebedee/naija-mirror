@extends('layouts.admin')
@section('title', 'Shop orders')
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Orders</h1>
    @can('shop.money')<p>Sold this month, before refunds: {{ $month->isEmpty() ? 'nothing yet' : $month->map(fn ($total, $code) => \App\Support\Money::label((int) $total, $code))->join(', ', ' and ') }}.</p>@endcan</div></div>
@if(\App\Services\Shop\Returns\Returns::ready())@include('admin.shop.care-links')@endif
<form method="post" action="{{ route('admin.shop.orders.find') }}" class="inline-form" role="search" aria-label="Orders">@csrf<label>Find an order<input name="find" maxlength="255" value="{{ $find }}" placeholder="{{ auth()->user()->canAccess('shop.customers') ? 'Order number or email' : 'Order number' }}"></label><button>Find</button></form>
<p>@if(\App\Services\Shop\Stock::hasBook() && Gate::any(['shop.stock', 'shop.purchases']))<a href="{{ route('admin.shop.stock') }}">Stock</a> @endif @if(\App\Services\Shop\Suppliers\Supply::isOn())@can('shop.purchases')<a href="{{ route('admin.shop.supplier-orders') }}">Supplier orders</a> @endcan @can('shop.production')<a href="{{ route('admin.shop.production') }}">Production</a> @endcan @endif @can('shop.money')<a href="{{ route('admin.shop.figures') }}">Shop figures</a> @if(\App\Services\Shop\Payments\Attempts::ready())@php($look = \App\Http\Controllers\Admin\ShopPaymentController::waiting())<a href="{{ route('admin.shop.payments') }}">Payments{{ $look ? ' ('.$look.' to look at)' : '' }}</a> @endif @endcan
@if($toSend)<a href="{{ route('admin.shop.orders') }}">Show all orders</a>@else<a href="{{ route('admin.shop.orders', ['show' => 'to-send']) }}">Show only parcels to send ({{ $waiting }})</a>@endif @if($problems > 0)<a href="{{ route('admin.shop.orders', ['show' => 'problems']) }}">Problems with a parcel ({{ $problems }})</a>@endif</p>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Order</th><th scope="col">When</th><th scope="col">What</th>@can('shop.money')<th scope="col">Paid</th>@endcan<th scope="col">Status</th></tr></thead>
        <tbody>
        @forelse($orders as $o)
            <tr><td><a href="{{ route('admin.shop.order', $o) }}">{{ $o->number() }}</a></td><td>{{ $o->paid_at?->format('j M Y, H:i') }}</td><td>{{ $o->items->map->label()->join('; ') }}</td>
                @can('shop.money')<td>{{ $o->total() }}{{ $o->provider === 'practice' ? ' (practice, no money)' : '' }}</td>@endcan<td>{{ $o->statusLabel() }}{{ $o->oversold ? ' · Not enough left' : '' }}{{ $o->points_short ? ' · Points used twice' : '' }}</td></tr>
        @empty
            <tr><td colspan="5">{{ $find !== '' ? 'No paid order found.' : ($toSend ? 'No parcels to send.' : 'No orders yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
    @unless(str_contains($find, '@')){{ $orders->links() }}@endunless
</div>
@endsection
