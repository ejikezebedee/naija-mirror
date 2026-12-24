@extends('layouts.admin')
@section('title', 'Order '.$order->number())
@section('content')
@php([$who, $money] = [auth()->user()->canAccess('shop.customers'), auth()->user()->canAccess('shop.money')])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.orders') }}">Orders</a></div><h1>Order {{ $order->number() }}</h1><p>{{ $order->statusLabel() }}. {{ $order->paid_at ? 'Paid '.$order->paid_at->format('j F Y, H:i').'.' : '' }}</p></div>@if($who && $money)<a href="{{ route('shop.order', $order->uuid) }}">See the buyer’s page</a>@endif</div>
@if($order->oversold && $order->isPaid())<div class="notice">You sold more than you had left. Get another one for this buyer, or refund them.</div>@endif
<div class="panel table-scroll">
    <h2>What they bought</h2>
    <table><tbody>
        @foreach($order->items as $item)<tr><td>{{ $item->label() }}@if($item->sku)<br><span class="muted">{{ $item->sku }}</span>@endif</td>@if($money)<td>{{ $item->total($order->currency) }}</td>@endif</tr>@endforeach
        @if($money && $order->needs_delivery)<tr><td>Delivery</td><td>{{ \App\Support\Money::label($order->delivery_minor, $order->currency) }}</td></tr>@endif
        @if($money)<tr><th scope="row">Total</th><td><strong>{{ $order->total() }}</strong>{{ $order->provider === 'practice' ? ' (practice, no money)' : '' }}</td></tr>@endif
    </tbody></table>
</div>
@if($who)
<div class="panel">
    <h2>The buyer</h2>
    <p>{{ $order->email }}</p>
    @if($order->delivery)
        <p class="preserve">{{ collect([$order->delivery['name'], $order->delivery['street'], trim($order->delivery['postcode'].' '.$order->delivery['city']), $order->delivery['region'], \Locale::getDisplayRegion('-'.$order->delivery['country'], 'en'), $order->delivery['phone']])->filter()->join("\n") }}</p>
    @elseif($order->needs_delivery)<p class="muted">The address was deleted 13 months after payment, as the privacy page says.</p>@endif
    @if($order->isPaid())<form method="post" action="{{ route('admin.shop.order.resend', $order) }}">@csrf<button>Send the receipt again</button></form>@endif
</div>
@elseif($order->delivery && $money)
<div class="panel"><h2>The buyer</h2><p>{{ \Locale::getDisplayRegion('-'.$order->delivery['country'], 'en') }}. Your role does not show who it is.</p></div>
@endif
@if($order->isPaid() && $order->needs_delivery && auth()->user()->canAccess('shop.send'))
<form class="panel" method="post" action="{{ route('admin.shop.order.sent', $order) }}">
    @csrf
    <h2>{{ $order->sent_at ? 'Sent '.$order->sent_at->format('j F Y') : 'Send the parcel' }}</h2>
    <label>Tracking number or link (optional)<input name="tracking" maxlength="200" value="{{ old('tracking', $order->tracking) }}"></label>
    <button class="primary">{{ $order->sent_at ? 'Save the tracking' : 'I have sent it. Tell the buyer' }}</button>
</form>
@endif
@if($events->isNotEmpty())
<div class="panel table-scroll">
    <h2>History</h2>
    <table><tbody>@foreach($events as $e)<tr><td>{{ $e->created_at->format('j M Y, H:i') }}</td><td>{{ $e->label() }}</td></tr>@endforeach</tbody></table>
</div>
@endif
@if($order->isPaid() && auth()->user()->canAccess('shop.refund'))
<details class="panel"><summary>Refund this order</summary>
    <p>First give the money back in your Paystack account. Then record it here: the downloads of this order close. No money moves from this page.</p>
    <form method="post" action="{{ route('admin.shop.order.refunded', $order) }}">@csrf<button>I refunded it at Paystack</button></form>
</details>
@endif
@endsection
