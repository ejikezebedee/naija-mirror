@extends('layouts.admin')
@section('title', 'Returns')
@section('content')
<div class="admin-heading"><div><div class="kicker">Shop</div><h1>Returns</h1><p>{{ $open === 0 ? 'Nobody is waiting.' : ($open === 1 ? 'One return needs something from you or the buyer.' : $open.' returns need something from you or the buyer.') }}</p></div></div>
@include('admin.shop.care-links')
@unless(\App\Support\ShopSwitch::Returns->isOn())<div class="notice">New requests are switched off on the page “Switches”. You can finish those you have.</div>@endunless
<nav class="filter" aria-label="Which returns">@foreach(['open' => 'Open', 'done' => 'Finished', 'all' => 'All'] as $key => $name)<a href="{{ route('admin.shop.returns', $key === 'open' ? [] : ['show' => $key]) }}" @if($show === $key) aria-current="true" class="pill" @endif>{{ $name }}</a> @endforeach</nav>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Return</th><th scope="col">Asked</th><th scope="col">What</th><th scope="col">Why</th><th scope="col">Order</th><th scope="col">How it stands</th></tr></thead>
        <tbody>
        @forelse($returns as $r)
            <tr><td><a href="{{ route('admin.shop.returns.show', $r) }}">{{ $r->number }}</a></td><td>{{ $r->created_at->format('j M Y, H:i') }}</td><td>{{ $r->items->map->label()->join('; ') }}</td><td>{{ $r->reasonLabel() }}</td>
                <td><a href="{{ route('admin.shop.order', $r->order) }}">{{ $r->order->number() }}</a></td><td>{{ \App\Models\ShopReturn::STATUSES[$r->status] ?? $r->status }}{{ $r->refundFailed() ? ' · The refund did not go' : '' }}</td></tr>
        @empty<tr><td colspan="6">{{ $show === 'open' ? 'No open returns.' : 'No returns yet.' }}</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $returns->links() }}
</div>
@endsection
