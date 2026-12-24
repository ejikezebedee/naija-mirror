@extends('layouts.admin')
@section('title', 'Shop orders')
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Orders</h1>
    @can('shop.money')<p>Sold this month: {{ $month->isEmpty() ? 'nothing yet' : $month->map(fn ($total, $code) => \App\Support\Money::label((int) $total, $code))->join(', ', ' and ') }}.</p>@endcan</div></div>
<p>@if($toSend)<a href="{{ route('admin.shop.orders') }}">Show all orders</a>@else<a href="{{ route('admin.shop.orders', ['show' => 'to-send']) }}">Show only parcels to send ({{ $waiting }})</a>@endif</p>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Order</th><th scope="col">When</th><th scope="col">What</th>@can('shop.money')<th scope="col">Paid</th>@endcan<th scope="col">Status</th></tr></thead>
        <tbody>
        @forelse($orders as $o)
            <tr><td><a href="{{ route('admin.shop.order', $o) }}">{{ $o->number() }}</a></td><td>{{ $o->paid_at?->format('j M Y, H:i') }}</td><td>{{ $o->items->map->label()->join('; ') }}</td>
                @can('shop.money')<td>{{ $o->total() }}{{ $o->provider === 'practice' ? ' (practice, no money)' : '' }}</td>@endcan<td>{{ $o->statusLabel() }}{{ $o->oversold ? ' · Not enough left' : '' }}</td></tr>
        @empty
            <tr><td colspan="5">{{ $toSend ? 'No parcels to send.' : 'No orders yet.' }}</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $orders->links() }}
</div>
@endsection
