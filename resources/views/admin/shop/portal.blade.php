@extends('layouts.admin')
@section('title', 'Orders for you')
@section('content')
<div class="admin-heading"><div><h1>Orders for you</h1><p>{{ $supplier ? 'What '.config('app.name').' ordered from '.$supplier->name.'.' : 'You are not connected with a supplier yet, or this page is closed for now. Ask the shop.' }}</p></div></div>
@if($orders !== null)
<div class="panel table-scroll"><table><thead><tr><th scope="col">Order</th><th scope="col">Sent</th><th scope="col">What</th><th scope="col">State</th></tr></thead><tbody>
    @forelse($orders as $o)<tr><td><a href="{{ route('admin.supply.show', $o->id) }}">{{ $o->number() }}</a></td><td>{{ $o->sent_at?->format('j M Y') }}</td><td>{{ $o->lines->map(fn ($l) => $l->quantity.' × '.$l->label())->join('; ') }}</td><td>{{ $o->order->isOff() && $o->status !== 'arrived' ? 'Stop: no longer wanted' : ['sent' => 'New: please say yes or no', 'confirmed' => 'You said yes', 'dispatched' => 'You sent it', 'arrived' => 'It arrived'][$o->status] }}</td></tr>@empty<tr><td colspan="4">No orders yet.</td></tr>@endforelse
</tbody></table>{{ $orders->links() }}</div>
@endif
@endsection
