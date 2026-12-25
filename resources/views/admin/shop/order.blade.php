@extends('layouts.admin')
@section('title', 'Order '.$order->number())
@section('content')
@php([$who, $money] = [auth()->user()->canAccess('shop.customers'), auth()->user()->canAccess('shop.money')])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.orders') }}">Orders</a></div><h1>Order {{ $order->number() }}</h1><p>{{ $order->statusLabel() }}. {{ $order->paid_at ? 'Paid '.$order->paid_at->format('j F Y, H:i').'.' : '' }}</p></div>@if($who && $money)<a href="{{ route('shop.order', $order->uuid) }}">See the buyer’s page</a>@endif</div>
@if($order->oversold && $order->isPaid())<div class="notice">You sold more than you had left. Get more for this buyer, or refund them.</div>@endif
<div class="panel table-scroll">
    <h2>What they bought</h2>
    <table><tbody>
        @foreach($order->items as $item)<tr><td>{{ $item->label() }}@if($item->sku)<br><span class="muted">{{ $item->sku }}</span>@endif @if($item->owed && $order->isPaid())<br><strong>{{ $item->owed }} more {{ $item->owed === 1 ? 'is' : 'are' }} needed.</strong> New stock is kept for this buyer. {{ $item->later_note }}@endif</td>@if($money)<td>{{ $item->total($order->currency) }}</td>@endif</tr>@endforeach
        @foreach($order->extras() as [$what, $cost])<tr><td>{{ $what }}</td>@if($money)<td>{{ $cost }}</td>@endif</tr>@endforeach
        @if($money)<tr><th scope="row">Total</th><td><strong>{{ $order->total() }}</strong>{{ $order->provider === 'practice' ? ' (practice, no money)' : '' }}</td></tr>@endif
    </tbody></table>
    @if($money && $order->taxLabel())<p class="muted">{{ $order->taxLabel() }}</p>@endif
    @if($order->delivery_days && $order->toSend())<p>The buyer was told: {{ $order->delivery_days }}</p>@endif
</div>
@foreach($order->items as $item)@if($item->artwork_id !== null && $item->artwork)
@php($made = $item->artwork->hasPrints())
<div class="panel">
    <h2>To print: {{ $item->label() }}</h2>
    @if(! $item->artwork->isIntact())<p class="notice">Do not print this. It is not what the customer approved. Ask the customer for the design again.</p>
    @elseif(! $made && $item->artwork->hasFailed())<div class="notice"><p>Some files for the printer could not be made.</p><form method="post" action="{{ route('admin.shop.order.prints', $order) }}">@csrf<button>Try again</button></form></div>
    @elseif(! $made && $order->isPaid())<p class="notice">The files for the printer are being made. Open this page again in a few minutes.</p>@endif
    <div class="order-designs">
    @foreach($item->artwork->sides() as $side)
        @php([$name, $area] = [\App\Services\Studio\DesignContent::SIDES[$side] ?? $side, $item->artwork->areas[$side]])
        <figure><img src="{{ route('admin.shop.order.design', [$order, $item, $side, 'picture']) }}" alt="{{ $name }} of the customer’s design" loading="lazy">
            <figcaption>{{ $name }}, {{ $area['w'] }} × {{ $area['h'] }} mm @if($order->isPaid() && $item->artwork->isIntact())<br>@foreach(array_keys(\App\Models\OrderArtwork::TYPES) as $type)@if(\Illuminate\Support\Facades\Storage::disk('local')->exists($item->artwork->printPath($side, $type)))<a href="{{ route('admin.shop.order.design', [$order, $item, $side, $type]) }}" download>{{ strtoupper($type) }}</a>@endif @endforeach @endif</figcaption></figure>
    @endforeach
    </div>
    <p class="muted">Approved by the customer on {{ $item->artwork->approved_at->format('j F Y, H:i') }}. Nothing changes it now. The PNG has no background.</p>
</div>
@endif @endforeach
@if($who)
<div class="panel">
    <h2>The buyer</h2>
    <p>{{ $order->email }}</p>
    @if($order->delivery)
        <p class="preserve">{{ collect([$order->delivery['name'], $order->delivery['street'], trim($order->delivery['postcode'].' '.$order->delivery['city']), $order->delivery['region'], \Locale::getDisplayRegion('-'.$order->delivery['country'], 'en'), $order->delivery['phone']])->filter()->join("\n") }}</p>
    @elseif($order->needs_delivery)<p class="muted">The address was deleted 13 months after payment, as the privacy page says.</p>@endif
    @if($order->gift_message)<h3>Message for the gift card</h3><p class="preserve">{{ $order->gift_message }}</p>@endif
    @if($order->billing)<h3>Bill to</h3><p class="preserve">{{ $order->billTo() }}</p>@if($order->billing['tax_number'] ?? '')<p class="muted">The site did not check this tax number.</p>@endif @endif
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
    <form method="post" action="{{ route('admin.shop.order.refunded', $order) }}">@csrf @if($order->needs_delivery && \App\Services\Shop\Stock::hasBook() && Gate::allows('shop.stock'))<label class="check"><input type="checkbox" name="put_back" value="1"> Put the pieces back into the stock: they are here and can be sold</label>@endif<button>I refunded it at Paystack</button></form>
</details>
@endif
@endsection
