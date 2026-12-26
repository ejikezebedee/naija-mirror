@extends('layouts.public')
@php($refunded = $order->status === \App\Models\ShopOrder::REFUNDED)
@section('title', ($order->isPaid() ? 'Thank you' : 'Your order').' | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single" aria-labelledby="order-title" data-cart-count="{{ (new \App\Support\Cart(session()->driver()))->size() }}" data-cart-minutes="{{ (int) config('session.lifetime') }}">
    <h1 id="order-title">{{ $order->isPaid() ? 'Thank you' : ($refunded ? 'This order was refunded' : 'Check your order') }}</h1>
    @if($order->isPaid())<p>{{ $order->receipt_sent_at ? 'We emailed your receipt with a link to this page.' : 'Keep the address of this page: it opens your order again.' }}</p>
    @elseif(session('payment'))<p role="status" class="notice">{{ session('payment') }}</p>@endif
    @if(session('address'))<p role="status" class="notice">{{ session('address') }}</p>@endif
    @if($replaced = $order->replaces())<p>These are the new pieces for your return {{ $replaced->number }}. You pay nothing.</p>@endif
    <dl class="order-lines">
        @foreach($order->items as $item)<div><dt>{{ $item->label() }}@if($item->later_note && (! $order->isPaid() || $item->owed))<span class="order-later">{{ $item->later_note }}</span>@elseif($order->isPaid() && $item->owed)<span class="order-later">{{ $item->owed < $item->quantity ? 'Part of this ('.$item->owed.') ' : 'This ' }}waits for new stock. We send it when it is here. Contact us if you do not want to wait.</span>@endif @if($item->artwork_id !== null && $item->artwork)<span class="own-design">@foreach($item->artwork->sides() as $side)<img src="{{ route('shop.order.design', [$order->uuid, $item->id, $side]) }}" width="90" alt="{{ \App\Services\Studio\DesignContent::SIDES[$side] ?? $side }} of your design" loading="lazy">@endforeach</span>@endif</dt><dd>{{ $item->total($order->currency) }}</dd></div>@endforeach
        @foreach($order->extras() as [$what, $cost])<div><dt>{{ $what }}</dt><dd>{{ $cost }}</dd></div>@endforeach
        <div class="order-total"><dt>{{ $order->isPaid() ? 'Paid' : 'Total' }}</dt><dd>{{ $order->total() }}</dd></div>
    </dl>
    @include('shop.refunds')
    @if($order->taxLabel())<p class="muted">{{ $order->taxLabel() }}</p>@endif
    @if($order->delivery_days && ! $order->sent_at && ! $refunded)<p>Delivery time: {{ $order->delivery_days }}</p>@endif
    @if($order->pickup)<p class="preserve">You collect it at {{ $order->pickup['name'] }}:
{{ $order->pickup['address'] }}@if($order->pickup['hours'])

{{ $order->pickup['hours'] }}@endif</p>@endif
    @if($order->gift_message)<p>Your message on the gift card:</p><blockquote class="gift-message">{{ $order->gift_message }}</blockquote>@endif
    @if($order->billing)<p class="preserve">Bill to:
{{ $order->billTo() }}</p>@endif
    @if(! $order->isPaid() && $order->needs_delivery && ($order->delivery['country'] ?? 'NG') !== 'NG' && \App\Support\Shop::customs())<p class="notice">{{ \App\Support\Shop::customs() }}</p>@endif
    @if($papers->isNotEmpty())
        <h2>Your papers</h2>
        <ul class="account-list">@foreach($papers as $d)@continue($d->isGone())
            @if($d->read() === null)<li>{{ $d->label() }}{{ $d->number ? ' '.$d->number : '' }} <span>{{ $d->issued_on->format('j F Y') }}, {{ $d->amount() }}. This paper cannot be opened now. <a href="{{ route('contact') }}">Contact us</a> and we help you.</span></li>@continue @endif
            <li><a href="{{ route('shop.order.paper', [$order->uuid, $d->uuid]) }}">{{ $d->label() }}{{ $d->number ? ' '.$d->number : '' }}</a> <span>{{ $d->issued_on->format('j F Y') }}, {{ $d->amount() }}.@if(\App\Services\Shop\Finance\PaperPdf::can($d)) <a href="{{ route('shop.order.paper.pdf', [$order->uuid, $d->uuid]) }}">Download as PDF<span class="sr-only"> {{ $d->label() }} {{ $d->number }}</span></a>@endif</span></li>
        @endforeach</ul>
    @endif
    @if($order->isPaid())
        @php($files = $order->items->filter(fn ($item) => $item->product?->file_path !== null))
        @foreach($files as $item)
            <p class="member-actions"><a class="member-join" href="{{ route('shop.download', [$order->uuid, $item->id]) }}" download>Download {{ $item->name }}</a><span class="muted">{{ strtoupper(pathinfo((string) $item->product->file_name, PATHINFO_EXTENSION)) }}, {{ max(0.1, round($item->product->file_size / 1048576, 1)) }} MB</span></p>
        @endforeach
        @if($order->needs_delivery && \App\Services\Shop\Shipping\Parcels::ready() && ($order->pickup || $order->shipping_state))
            @include('partials.order-parcels')
        @elseif($order->needs_delivery)<p>{{ $order->sent_at ? 'Your parcel was sent on '.$order->sent_at->format('j F Y').'.' : 'We email you when your parcel is on its way.' }}@if($order->tracking) Tracking: <strong>{{ $order->tracking }}</strong>@endif</p>@endif
        @include('partials.order-returns')
        <p class="muted">Order {{ $order->number() }}. @if(\App\Services\Shop\Care\Tickets::isOpen())<a href="{{ route('shop.order.question', $order->uuid) }}">Contact us</a>@else<a href="{{ route('contact') }}">Contact us</a>@endif if something is wrong.</p>
    @elseif($payUrl)
        <p>You are charged in {{ \App\Support\Shop::currencyName($order->currency) }}. If your card is in another currency, your bank changes the amount at its own rate.</p>
        @if($order->provider === 'paystack')<p>You pay on Paystack’s secure page. Your card number never reaches us.</p>@endif
        <p class="member-actions"><a class="member-join" href="{{ $payUrl }}" rel="nofollow">Pay {{ $order->total() }}</a><a class="member-gift" href="{{ route('shop.cart') }}">Change something</a></p>
    @elseif(! $refunded)
        <p>This order cannot be paid now. <a href="{{ route('shop') }}">Start a new one</a>. If you already paid, do not pay again: we email you when it is confirmed. <a href="{{ route('contact') }}">Contact us</a> if you need help.</p>
    @else @include('partials.order-returns')
    @endif
</section>
@endsection
