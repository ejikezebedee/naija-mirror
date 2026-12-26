@extends('layouts.admin')
@section('title', 'Receipts and invoices')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.orders') }}">Orders</a></div><h1>Receipts and invoices</h1><p>The site makes them by itself. The buyer opens them on the page of the order. They never change. Money that goes back gets its own paper.</p></div>@can('shop.settings')<a class="plain-link" href="{{ route('admin.shop.seller') }}">Your details for invoices</a>@endcan</div>
@unless(\App\Services\Shop\Finance\Documents::isOn())<div class="notice">Receipts and invoices are switched off on the Shop page. No new ones are made.</div>@endunless
@if($missing !== [])<div class="notice">No invoice is made yet. Buyers get a payment confirmation. Still needed: {{ implode(', ', $missing) }}.</div>@endif
<form class="panel" method="get" action="{{ route('admin.shop.papers') }}"><h2>Find</h2>
    <div class="field-pair"><label>Number of the paper or the order<input name="find" maxlength="40" value="{{ $find }}"></label>
    <label>Kind<select name="kind"><option value="">All</option>@foreach(\App\Models\ShopDocument::KINDS as $key => $name)<option value="{{ $key }}" @selected($kind === $key)>{{ $name }}</option>@endforeach</select></label></div>
    <button>Find</button></form>
<div class="panel table-scroll" tabindex="0" role="group" aria-label="Papers"><table><caption>{{ $papers->total() }} {{ $papers->total() === 1 ? 'paper' : 'papers' }}</caption><thead><tr><th scope="col">Day</th><th scope="col">Paper</th><th scope="col">Order</th><th scope="col">Amount</th><th scope="col">Again</th></tr></thead><tbody>
@forelse($papers as $d)<tr><td>{{ $d->issued_on->format('j M Y') }}</td><td>@if($d->isGone()){{ $d->label() }} {{ $d->number }}<br><span class="muted">Its time is over. Only its {{ $d->number === null ? 'day' : 'number, day' }} and amount are kept.</span>@else<a class="plain-link" href="{{ route('admin.shop.papers.show', $d) }}">{{ $d->label() }} {{ $d->number }}</a>@endif</td>
    <td><a class="plain-link" href="{{ route('admin.shop.order', $d->order_id) }}">{{ $d->order->number() }}</a></td><td>{{ $d->amount() }}</td><td>@if(! $d->isGone())<form method="post" action="{{ route('admin.shop.papers.send', $d) }}">@csrf<button>Email the link<span class="sr"> to {{ $d->label() }} {{ $d->number }}, order {{ $d->order->number() }}</span></button></form>@endif</td></tr>
@empty<tr><td colspan="5">Nothing found.</td></tr>@endforelse
</tbody></table></div>
{{ $papers->links() }}
@endsection
