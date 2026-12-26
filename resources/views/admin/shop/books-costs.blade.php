@extends('layouts.admin')
@section('title', 'Type a cost')
@section('content')
@php($kinds = array_diff_key(\App\Models\ShopBookNote::KINDS, array_flip(\App\Models\ShopBookNote::GAPS)))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.books') }}">Books</a></div><h1>Type a cost</h1><p>Money the site cannot know about: what you paid for advertising, for a purchase, or what the payment company sent to your bank. The site moves no money. It only writes it down.</p></div></div>
@include('admin.shop.books-links')
@if(\App\Services\Shop\Finance\Books::isOn())
@can('shop.books-write')
<form class="panel" method="post" action="{{ route('admin.shop.books.costs.store') }}">@csrf<input type="hidden" name="form" value="{{ \Illuminate\Support\Str::uuid() }}">
    <h2>Write it down</h2>
    <label>What was it?<select name="kind" required>@foreach($kinds as $kind => [$name])<option value="{{ $kind }}" @selected(old('kind', $asked['kind'] ?? '') === $kind)>{{ $name }}</option>@endforeach</select></label>
    <div class="field-pair"><label>Amount<input name="amount" inputmode="decimal" maxlength="20" required autocomplete="off" value="{{ old('amount') }}"></label>
    <label>Currency<select name="currency">@foreach(\App\Support\Money::CURRENCIES as $code => $sign)<option value="{{ $code }}" @selected(old('currency', 'USD') === $code)>{{ $code }} ({{ $sign }})</option>@endforeach</select></label></div>
    <label>Day<input type="date" name="day" required max="{{ now('UTC')->toDateString() }}" value="{{ old('day', now('UTC')->toDateString()) }}"></label>
    <label>Order number (only for a carrier, or money a bank took or gave back)<input name="order" maxlength="8" autocomplete="off" value="{{ old('order', is_string($asked['order'] ?? null) ? $asked['order'] : '') }}"></label>
    <label>Purchase (only when you paid one)<select name="purchase"><option value="">None</option>@foreach($purchases as $p)@php($sum = $p->lines->sum(fn ($l) => ($l->received + $l->damaged) * (int) $l->unit_minor) + (int) $p->delivery_minor)<option value="{{ $p->id }}" @selected((string) old('purchase', $asked['purchase'] ?? '') === (string) $p->id)>{{ $p->number() }}, {{ $p->supplier->name }}, {{ \App\Support\Money::label($sum, $p->currency) }}{{ isset($paid[$p->id]) ? ', paid '.\App\Support\Money::label((int) $paid[$p->id], $p->currency) : '' }}</option>@endforeach</select></label>
    <label>Product (only for advertising of one product)<select name="product"><option value="">For the whole shop</option>@foreach($products as $id => $name)<option value="{{ $id }}" @selected((string) old('product') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
    <label>Your note (optional, no names of buyers)<input name="about" maxlength="200" value="{{ old('about') }}"></label>
    <button class="primary">Write it down</button>
</form>
@endcan
@endif
<div class="panel table-scroll" tabindex="0" role="group" aria-label="What you typed"><table><caption>What you typed</caption><thead><tr><th scope="col">Day</th><th scope="col">What</th><th scope="col">Amount</th><th scope="col">Note</th><th scope="col">Wrong?</th></tr></thead><tbody>
@forelse($notes as $n)<tr><td>{{ $n->day->format('j M Y') }}</td><td>{{ $n->label() }}@if($n->order)<br><span class="muted">Order {{ $n->order->number() }}</span>@endif @if($n->purchase_id)<br><span class="muted">P-{{ $n->purchase_id }}</span>@endif @if($n->product)<br><span class="muted">{{ $n->product->name }}</span>@endif</td>
    <td>{{ $n->amount() }}</td><td>{{ $n->about }}</td><td>@if($n->withdrawn_at)Taken back on {{ $n->withdrawn_at->format('j M Y') }}@elsecan('shop.books-write')<form method="post" action="{{ route('admin.shop.books.costs.withdraw', $n) }}">@csrf @method('DELETE')<button>Take back<span class="sr"> {{ $n->label() }}, {{ $n->amount() }}, {{ $n->day->format('j M Y') }}</span></button></form>@endcan</td></tr>
@empty<tr><td colspan="5">Nothing yet.</td></tr>@endforelse
</tbody></table></div>
{{ $notes->links() }}
@endsection
