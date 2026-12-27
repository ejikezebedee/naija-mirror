@extends('layouts.admin')
@section('title', 'Order '.$order->number())
@section('content')
@php([$who, $money] = [auth()->user()->canAccess('shop.customers'), auth()->user()->canAccess('shop.money')])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.orders') }}">Orders</a></div><h1>Order {{ $order->number() }}</h1><p>{{ $order->statusLabel() }}. {{ $order->paid_at ? 'Paid '.$order->paid_at->format('j F Y, H:i').'.' : '' }}</p></div>@if($who && $money)<a href="{{ route('shop.order', $order->uuid) }}">See the buyer’s page</a>@endif</div>
@if(\App\Services\Shop\Returns\Returns::ready())
@if($replaced = $order->replaces())<div class="notice">New pieces for return <a href="{{ route('admin.shop.returns.show', $replaced) }}">{{ $replaced->number }}</a>. The buyer pays nothing.</div>@endif
@foreach($order->returns()->get() as $r)<div class="notice"><a href="{{ route('admin.shop.returns.show', $r) }}">{{ $r->title() }}</a>: {{ mb_strtolower(\App\Models\ShopReturn::STATUSES[$r->status] ?? $r->status) }}.</div>@endforeach
@endif
@php([$desk, $onHold] = [\App\Services\Shop\OrderDesk::isOn(), \App\Services\Shop\OrderDesk::holds($order)])
@if($onHold)<div class="notice"><strong>On hold</strong> since {{ $order->held_at->format('j F Y') }}: {{ \App\Services\Shop\OrderDesk::REASONS[$order->held_reason] ?? 'Another reason' }}. Nothing of it can be packed, sent or ordered from a supplier. @can('shop.send')<form method="post" action="{{ route('admin.shop.order.release', $order) }}">@csrf<button>End the hold</button></form>@endcan</div>@endif
@if(\App\Models\ProductRecall::ready())@foreach(\App\Models\ProductRecall::ofOrder($order) as $unsafe)<div class="notice"><strong>A safety notice is about something in this order:</strong> {{ $unsafe->product_name }}{{ $unsafe->sizes === null ? '' : ', '.implode(', ', $unsafe->sizes) }}.@can('shop.recalls') <a href="{{ route('admin.shop.recalls.show', $unsafe) }}">Read it</a>@endcan</div>@endforeach @endif
@if($order->oversold && $order->isPaid())<div class="notice">You sold more than you had left. Get more for this buyer, or refund them.</div>@endif
@if($order->points_short && $order->isPaid())<div class="notice">The buyer had used these points for another order when this payment came in, so {{ $order->points_used }} points took {{ \App\Support\Money::label($order->points_minor, $order->currency) }} off that they did not have. Decide yourself: send it, ask the buyer, or refund.</div>@endif
<div class="panel table-scroll">
    <h2>What they bought</h2>
    <table><tbody>
        @foreach($order->items as $item)<tr><td>{{ $item->label() }}@if($item->sku)<br><span class="muted">{{ $item->sku }}</span>@endif @if($item->owed && $order->isPaid())<br><strong>{{ $item->owed }} more {{ $item->owed === 1 ? 'is' : 'are' }} needed.</strong> New stock is kept for this buyer. {{ $item->later_note }}@endif</td>@if($money)<td>{{ $item->total($order->currency) }}</td>@endif</tr>@endforeach
        @foreach($order->extras() as [$what, $cost])<tr><td>{{ $what }}</td>@if($money)<td>{{ $cost }}</td>@endif</tr>@endforeach
        @if($money)<tr><th scope="row">Total</th><td><strong>{{ $order->total() }}</strong>{{ $order->provider === 'practice' ? ' (practice, no money)' : '' }}</td></tr>@endif
    </tbody></table>
    @if($money && $order->taxLabel())<p class="muted">{{ $order->taxLabel() }}</p>@endif
    @if($order->download_wish)<p>The buyer agreed on {{ $order->download_wish_at?->format('j F Y, H:i') }} UTC to get the download at once: <q lang="{{ \App\Support\DownloadWish::language($order->download_wish) }}">{{ $order->download_wish }}</q></p>@endif
    @if($order->delivery_days && $order->toSend())<p>The buyer was told: {{ $order->delivery_days }}</p>@endif
    @if($order->pickup)<p class="preserve"><strong>The buyer collects it at {{ $order->pickup['name'] }}</strong>
{{ $order->pickup['address'] }}</p>@endif
</div>
@foreach($order->items as $item)@if($item->artwork_id !== null && $item->artwork)
@php($made = $item->artwork->hasPrints())
<div class="panel">
    <h2>To print: {{ $item->label() }}</h2>
    @if(! $item->artwork->isIntact())<p class="notice">Do not print this. It is not what the customer approved. Ask the customer for the design again.</p>
    @elseif(! $made && $item->artwork->hasFailed())<div class="notice"><p>Some files for the printer could not be made.</p>@if(Gate::any(\App\Services\Shop\OrderDesk::WORK))<form method="post" action="{{ route('admin.shop.order.prints', $order) }}">@csrf<button>Try again</button></form>@endif</div>
    @elseif(! $made && $order->isPaid())<p class="notice">The files for the printer are being made. Open this page again in a few minutes.</p>@endif
    <div class="order-designs">
    @foreach($item->artwork->sides() as $side)
        @php([$name, $area] = [\App\Services\Studio\DesignContent::SIDES[$side] ?? $side, $item->artwork->areas[$side]])
        <figure><img src="{{ route('admin.shop.order.design', [$order, $item, $side, 'picture']) }}" alt="{{ $name }} of the customer’s design" loading="lazy">
            <figcaption>{{ $name }}, {{ $area['w'] }} × {{ $area['h'] }} mm @if($order->isPaid() && $item->artwork->isIntact() && auth()->user()->canAccess('shop.production'))<br>@foreach(array_keys(\App\Models\OrderArtwork::TYPES) as $type)@if(\Illuminate\Support\Facades\Storage::disk('local')->exists($item->artwork->printPath($side, $type)))<a href="{{ route('admin.shop.order.design', [$order, $item, $side, $type]) }}" download>{{ strtoupper($type) }}</a>@endif @endforeach @endif</figcaption></figure>
    @endforeach
    </div>
    <p class="muted">Approved by the customer on {{ $item->artwork->approved_at->format('j F Y, H:i') }}. Nothing changes it now. The PNG has no background.</p>
</div>
@endif @endforeach
@includeWhen($desk, 'admin.shop.order-desk')
@include('admin.shop.order-files')
@include('admin.shop.order-supply')
@include('admin.shop.order-money')
@if($who)
<div class="panel">
    <h2>The buyer</h2>
    <p>{{ $order->email }}</p>
    @if($order->delivery && $order->pickup)
        <p class="preserve">{{ collect([$order->delivery['name'], $order->delivery['phone']])->filter()->join("\n") }}</p>
    @elseif($order->delivery)
        <p class="preserve">{{ collect([$order->delivery['name'], ...\App\Support\AddressFormat::lines($order->delivery), $order->delivery['phone']])->filter()->join("\n") }}</p>
    @elseif($order->needs_delivery)<p class="muted">The address was deleted 13 months after payment, as the privacy page says.</p>@endif
    @if($order->gift_message)<h3>Message for the gift card</h3><p class="preserve">{{ $order->gift_message }}</p>@endif
    @if($order->billing)<h3>Bill to</h3><p class="preserve">{{ $order->billTo() }}</p>@if($order->billing['tax_number'] ?? '')<p class="muted">The site did not check this tax number.</p>@endif @endif
    @if(\App\Services\Shop\Care\Tickets::ready() && Gate::check('shop.care') && Gate::check('shop.customers'))<p><a href="{{ route('admin.shop.tickets.new', $order) }}">Write to the buyer</a></p>@if(\App\Services\Shop\Care\CustomerFile::isOn())<p><a href="{{ route('admin.shop.customers.show', $order->email_hash) }}">Everything about this buyer</a></p>@endif @foreach(\App\Models\ShopTicket::query()->where('order_id', $order->id)->orderBy('id')->get() as $t)<p><a href="{{ route('admin.shop.tickets.show', $t) }}">Message {{ $t->number }}</a>: {{ mb_strtolower(\App\Models\ShopTicket::STATUSES[$t->status] ?? $t->status) }}</p>@endforeach @endif
    @if($order->isPaid())<form method="post" action="{{ route('admin.shop.order.resend', $order) }}">@csrf<button>Send the receipt again</button></form>@endif
</div>
@elseif($order->delivery && $money)
<div class="panel"><h2>The buyer</h2><p>{{ \Locale::getDisplayRegion('-'.$order->delivery['country'], 'en') }}. Your role does not show who it is.</p></div>
@endif
@if(\App\Services\Shop\Shipping\Parcels::isOn() && $order->needs_delivery)
@include('admin.shop.parcels')
@elseif($order->isPaid() && $order->needs_delivery && (! $onHold || $order->sent_at) && auth()->user()->canAccess('shop.send'))
<form class="panel" method="post" action="{{ route('admin.shop.order.sent', $order) }}" data-once>
    @csrf
    <h2>{{ $order->sent_at ? 'Sent '.$order->sent_at->format('j F Y') : 'Send the parcel' }}</h2>
    <label>Tracking number or link (optional)<input name="tracking" maxlength="200" value="{{ old('tracking', $order->tracking) }}"></label>
    <button class="primary">{{ $order->sent_at ? 'Save the tracking' : 'I have sent it. Tell the buyer' }}</button>
</form>
@endif
@includeWhen(\App\Services\Shop\Returns\Returns::ready() && Gate::check('shop.care') && Gate::check('shop.refund') && $order->toSend(), 'admin.shop.order-cancel')
@if($events->isNotEmpty())
<div class="panel table-scroll">
    <h2>History</h2>
    <table><tbody>@foreach($events as $e)<tr><td>{{ $e->created_at->format('j M Y, H:i') }}</td><td>{{ $e->label() }}@if($e->user) <span class="muted">by {{ $e->user->name }}</span>@endif</td></tr>@endforeach</tbody></table>
</div>
@endif
@include('admin.shop.refunds')
@endsection
