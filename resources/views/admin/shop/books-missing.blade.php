@extends('layouts.admin')
@section('title', 'What is missing')
@section('content')
@php($M = \App\Support\Money::class)
@php($write = \App\Services\Shop\Finance\Books::isOn() && auth()->user()->canAccess('shop.books-write'))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.books') }}">Books</a></div><h1>What is missing</h1><p>While a cost is missing, the site shows the profit as “Not known”. It never counts a missing cost as 0.</p></div></div>
@include('admin.shop.books-links')
@if($errors->any())<div class="notice" role="alert">{{ $errors->first() }}</div>@endif
@if($notBooked->isNotEmpty())<section class="panel" aria-labelledby="miss-book"><h2 id="miss-book">Orders that are not in the books</h2><p>Their numbers do not add up, or the last try failed. The site tries again every hour. If one stays here, tell the person who looks after the site.</p><ul class="plain-list">@foreach($notBooked as $o)<li>@can('shop.orders')<a class="plain-link" href="{{ route('admin.shop.order', $o) }}">Order {{ $o->number() }}</a>@else Order {{ $o->number() }}@endcan, {{ $o->total() }}</li>@endforeach</ul></section>@endif
@if($disputes->isNotEmpty())<section class="panel" aria-labelledby="miss-bank"><h2 id="miss-bank">Payments a buyer’s bank questioned</h2><p>The site knows that the bank asked, and not how it ended. Your Paystack account shows it, under Disputes. If the bank took the money, write down how much. If it is closed and the bank took nothing, say so here. Until then the profit is not final.</p>
    <ul class="plain-list">@foreach($disputes as $d)<li>Order {{ $d->order->number() }}, {{ $d->amount() }}: {{ $d->dispute === 'open' ? 'still open' : 'closed' }}. @if($write)<a class="plain-link" href="{{ route('admin.shop.books.costs', ['kind' => 'chargeback', 'order' => $d->order->number()]) }}">Write down what the bank took<span class="sr"> for order {{ $d->order->number() }}</span></a>@if($d->dispute === 'closed')<form method="post" action="{{ route('admin.shop.books.missing.dispute', $d) }}">@csrf<button>The bank took nothing<span class="sr"> for order {{ $d->order->number() }}</span></button></form>@endif @endif</li>@endforeach</ul></section>@endif
@if($purchases !== [])<section class="panel" aria-labelledby="miss-buy"><h2 id="miss-buy">Purchases without the cost of a piece</h2><p>Something came in these purchases, and what one piece cost is not written down. A purchase that was ordered cannot be changed. Write the cost where the pieces went: at the orders and at the lost pieces on this page.</p><ul class="plain-list">@foreach($purchases as $id)<li>@can('shop.purchases')<a class="plain-link" href="{{ route('admin.shop.purchases.show', $id) }}">P-{{ $id }}</a>@else P-{{ $id }}@endcan</li>@endforeach</ul></section>@endif
@if($deliveries !== [])<section class="panel" aria-labelledby="miss-way"><h2 id="miss-way">Delivery of purchases</h2><p>These purchases came, and what their delivery cost is not written down. If it cost nothing, write 0.</p>
    @foreach($deliveries as $p)
    @if($write)<form method="post" action="{{ route('admin.shop.books.missing.delivery', $p['id']) }}" class="inline-form">@csrf
        <label>What did the delivery of P-{{ $p['id'] }} cost you, in {{ $p['currency'] }}?<input name="amount" inputmode="decimal" maxlength="20" required autocomplete="off"></label>
        <button>Save<span class="sr"> the delivery cost of P-{{ $p['id'] }}</span></button></form>
    @else<p>The delivery of P-{{ $p['id'] }}</p>@endif
    @endforeach
</section>@endif
@if($lost !== [])<section class="panel" aria-labelledby="miss-lost"><h2 id="miss-lost">Lost, damaged or used pieces</h2><p>They left the shelf without a buyer, or arrived damaged. No purchase says what they cost. A number you lowered on the page of a product counts as lost. If it was a mistake, correct the number there: then nothing is asked here.</p>
    @foreach($lost as $l)
    @if($write)<form method="post" action="{{ route('admin.shop.books.missing.lost', $l['id']) }}" class="inline-form">@csrf
        <label>{{ $l['what'] }}, {{ \Illuminate\Support\Carbon::parse($l['day'])->format('j M Y') }}: what did {{ $l['quantity'] }} {{ $l['quantity'] === 1 ? 'piece' : 'pieces together' }} cost you?<input name="amount" inputmode="decimal" maxlength="20" required autocomplete="off"></label>
        @if($l['currency'] === \App\Services\Shop\Finance\Missing::ANY)<label>Currency<select name="currency">@foreach($M::CURRENCIES as $code => $sign)<option value="{{ $code }}" @selected($code === 'USD')>{{ $code }} ({{ $sign }})</option>@endforeach</select></label>
        @else<input type="hidden" name="currency" value="{{ $l['currency'] }}"><span>{{ $l['currency'] }}</span>@endif
        <button>Save<span class="sr"> the cost of {{ $l['what'] }}</span></button></form>
    @else<p>{{ $l['what'] }}, {{ $l['quantity'] }} {{ $l['quantity'] === 1 ? 'piece' : 'pieces' }}</p>@endif
    @endforeach
</section>@endif
@if($papers !== [])<section class="panel" aria-labelledby="miss-paper"><h2 id="miss-paper">Papers that could not be made</h2><p>The site makes no invoice or credit note when something it needs is not there. Ask your tax adviser what these need.</p><ul class="plain-list">@foreach($papers as [$o, $reason])<li>@can('shop.orders')<a class="plain-link" href="{{ route('admin.shop.order', $o) }}">Order {{ $o->number() }}</a>@else Order {{ $o->number() }}@endcan, paid {{ $o->paid_at->format('j M Y') }}: {{ $reason }}</li>@endforeach</ul></section>@endif
@forelse($gaps as $id => $gap)
@php($o = $orders->getCollection()->firstWhere('id', $id))
<section class="panel" aria-labelledby="miss-{{ $id }}"><h2 id="miss-{{ $id }}">Order {{ $o->number() }}</h2><p class="muted">Paid {{ $o->paid_at->format('j F Y') }}, {{ $o->total() }}</p>
    @foreach($gap['pieces'] as $piece)
    @if($piece['owed'] > 0)<p>{{ $piece['owed'] }} of {{ $piece['label'] }} {{ $piece['owed'] === 1 ? 'was' : 'were' }} not there when the buyer paid. The cost is taken from your purchases when {{ $piece['owed'] === 1 ? 'it leaves' : 'they leave' }}.</p>@endif
    @php($now = $piece['quantity'] - $piece['owed'])
    @continue($now === 0)
    @if($write)<form method="post" action="{{ route('admin.shop.books.pieces', $piece['id']) }}" class="inline-form">@csrf
        <label>What did {{ $piece['label'] }} cost you, {{ $now }} {{ $now === 1 ? 'piece' : 'pieces together' }}?<input name="amount" inputmode="decimal" maxlength="20" required autocomplete="off"></label>
        <label>Currency<select name="currency">@foreach($M::CURRENCIES as $code => $sign)<option value="{{ $code }}" @selected($code === $o->currency)>{{ $code }} ({{ $sign }})</option>@endforeach</select></label>
        <button>Save<span class="sr"> the cost of {{ $piece['label'] }}, order {{ $o->number() }}</span></button></form>
    @else<p>The cost of {{ $piece['label'] }}, {{ $now }} {{ $now === 1 ? 'piece' : 'pieces' }}</p>@endif
    @endforeach
    @if($gap['delivery'])<p>What the carrier took is not known. @if($write)Write it on the parcel, or <a class="plain-link" href="{{ route('admin.shop.books.costs', ['kind' => 'delivery', 'order' => $o->number()]) }}">here<span class="sr">, for order {{ $o->number() }}</span></a>.@endif</p>@endif
    @if($gap['dispute'])<p>The buyer’s bank questioned this payment, and how it ended is not written down. It is in the list above.</p>@endif
    @if($gap['fee'])<p>The fee of the payment company is not known. @if($write)<a class="plain-link" href="{{ route('admin.shop.books.costs', ['kind' => 'fee', 'order' => $o->number()]) }}">Write it down<span class="sr"> for order {{ $o->number() }}</span></a>@endif</p>@endif
</section>
@empty
<section class="panel"><h2>Orders</h2><p>{{ $orders->isEmpty() ? 'Nobody has bought anything with real money yet.' : 'Every cost of these orders is written down.' }}</p></section>
@endforelse
{{ $orders->links() }}
<p class="muted">The cost of a piece comes from your purchases, from supplier orders or from your workshop. Of your purchases, the site takes the oldest pieces that were there when the order was paid, or when they were sent if they came later. Pieces that are sent a second time cost a second time. When a purchase or a supplier says the cost after you typed one, that one counts and not yours. Pieces you had without a purchase have no known cost until you write it here.</p>
@endsection
