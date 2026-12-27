@extends('layouts.admin')
@section('title', 'Supplier order '.$o->number())
@section('content')
@php($money = \App\Support\Money::class)
@php([$buys, $approves, $draft] = [Gate::allows('shop.purchases'), Gate::allows('shop.supply_approve'), $o->isDraft()])
@php($step = fn (string $to) => route('admin.shop.supplier-orders.step', [$o, $to]))
@php($typed = fn (?int $minor) => $minor === null ? '' : \App\Support\Csv::money($minor))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.supplier-orders') }}">Supplier orders</a> / @can('shop.orders')<a href="{{ route('admin.shop.order.supply', $o->order_id) }}">Order {{ $o->order->number() }}</a>@else Order {{ $o->order->number() }} @endcan</div><h1>{{ $o->number() }}, {{ $o->supplier->name }}</h1>
    <p>{{ $o::STATUSES[$o->status] }}.{{ $o->ended_note ? ' '.$o->ended_note : '' }}{{ $o->isRunning() && $o->expected_on ? ' Expected '.$o->expected_on->format('j F Y').'.' : '' }}</p></div></div>
@include('admin.shop.stock-links')
@if($o->isLate())<div class="notice">This is late. Ask the supplier, and write down the new day below.</div>@endif
@if($o->order->isOff() && ! in_array($o->status, [...$o::ENDED, 'arrived'], true))<div class="notice">The customer’s order was cancelled or refunded. Cancel this order, and tell the supplier if they have it already.</div>@endif
@if($o->status === 'refused')<div class="notice">Their pieces are free again. @can('shop.orders')<a href="{{ route('admin.shop.order.supply', $o->order_id) }}">Choose another supplier</a>, or refund the buyer.@endcan</div>@endif
@if($o->problem_at && ! $o->problem_solved_at)<div class="notice">Problem: {{ $o->problem }}</div>@endif
@if($draft && $buys)
<form class="panel" method="post" action="{{ route('admin.shop.supplier-orders.update', $o) }}">@csrf @method('PUT')<h2>What it costs you</h2>
    <p>Write what the supplier told you. The site asks nobody and converts nothing.</p>
    <div class="field-pair"><label>Currency<select name="currency">@foreach($money::CURRENCIES as $code => $sign)<option @selected(old('currency', $o->currency) === $code)>{{ $code }}</option>@endforeach</select></label>
        <label>Their delivery, 0 when it is free<input name="delivery" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('delivery', $typed($o->delivery_minor)) }}"></label>
    @foreach($o->lines as $l)<label>One piece of {{ $l->label() }} ({{ $l->quantity }} wanted{{ $l->their_code ? ', their code '.$l->their_code : '' }})<input name="unit[{{ $l->id }}]" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('unit.'.$l->id, $typed($l->unit_minor)) }}"></label>@endforeach</div>
    <fieldset class="supply-line"><legend>Where they send it</legend>
        <label class="check"><input type="radio" name="ship_to" value="shop" @checked(old('ship_to', $o->ship_to) === 'shop')> To me first</label>
        <label class="check"><input type="radio" name="ship_to" value="buyer" @checked(old('ship_to', $o->ship_to) === 'buyer') @disabled(! $direct || $o->order->pickup !== null)> Straight to the buyer{{ $o->order->pickup !== null ? ' (not possible: the buyer collects this order)' : ($direct ? '. The supplier gets the name, address and phone number, never the email address or the price' : ' (switched off on the Shop page)') }}</label></fieldset>
    <label>Note for the supplier (optional)<textarea name="note" rows="3" maxlength="1000">{{ old('note', $o->note) }}</textarea></label>
    <button class="primary">Save</button></form>
@endif
<div class="panel table-scroll"><h2>The order</h2>
    <table><thead><tr><th scope="col">Product</th><th scope="col">Pieces</th><th scope="col">One costs</th><th scope="col">Together</th>@if($draft && $buys)<th scope="col"><span class="sr">Remove</span></th>@endif</tr></thead><tbody>
    @foreach($o->lines as $l)<tr><td>{{ $l->label() }}{{ $l->again_of ? ', made again for J-'.$l->again_of : '' }}@if($l->sku || $l->their_code)<br><span class="muted">{{ collect([$l->sku, $l->their_code ? 'their code '.$l->their_code : null])->filter()->join(' / ') }}</span>@endif</td><td>{{ $l->quantity }}</td><td>{{ $o->money($l->unit_minor) }}</td><td>{{ $l->unit_minor === null ? '' : $o->money($l->unit_minor * $l->quantity) }}</td>
        @if($draft && $buys)<td><form method="post" action="{{ route('admin.shop.supplier-orders.unline', [$o, $l->id]) }}">@csrf @method('DELETE')<button aria-label="Remove {{ $l->label() }}">Remove</button></form></td>@endif</tr>@endforeach
    <tr><td>Their delivery</td><td></td><td></td><td>{{ $o->money($o->delivery_minor) }}</td></tr>
    <tr><th scope="row">Total</th><td></td><td></td><td><strong>{{ $o->money($o->costs()) }}</strong></td></tr>
    </tbody></table>
    @can('shop.money')<p>@if($o->earned() === null)The buyer paid in {{ $o->order->currency }}, so the site cannot compare it with the cost.@else The buyer paid {{ $money::label($o->earned(), $o->currency) }} for these pieces, without delivery and after discounts.@if(! $o->lacksCosts()) That leaves {{ $o->earned() < $o->costs() ? '−' : '' }}{{ $money::label(abs($o->earned() - $o->costs()), $o->currency) }}, before tax and payment fees.@endif @endif</p>@endcan
    <p>They send it {{ $o->ship_to === 'buyer' ? 'straight to the buyer.' : 'to you.' }}{{ $o->ship_to === 'shop' && $address === null ? ' You did not write your address on the Supplier orders page yet.' : '' }}</p>
    @if($o->note)<p class="preserve">Note for the supplier: {{ $o->note }}</p>@endif
    <p><a href="{{ route('admin.shop.supplier-orders.sheet', $o) }}">Open the order to print</a> · <a href="{{ route('admin.shop.supplier-orders.csv', $o) }}" download>Download as a table (CSV)</a></p>
    @if($o->jobs->isNotEmpty())<p>Production jobs: @foreach($o->jobs as $j)@can('shop.production')<a href="{{ route('admin.shop.production.show', $j) }}">{{ $j->number() }}</a>@else{{ $j->number() }}@endcan ({{ $j->statusLabel() }}){{ $loop->last ? '' : ', ' }}@endforeach</p>@endif
</div>
@if($draft)
<div class="panel"><h2>Approve</h2>
    @if($approves)<p>After this the order may cost you money. Nothing is sent yet.</p>
    <form method="post" action="{{ $step('approve') }}">@csrf @if($o->earned() === null || $o->costs() > $o->earned())<label class="check"><input type="checkbox" name="sure" value="1"> {{ $o->earned() === null ? 'I looked at the cost myself: the currencies differ' : 'I know that this costs more than the buyer paid' }}</label>@endif<button class="primary" @disabled($o->lacksCosts())>Approve it</button>@if($o->lacksCosts())<p class="muted">First write down every cost above.</p>@endif</form>
    @else<p>This waits for somebody who may approve supplier orders.</p>@endif</div>
@elseif($o->status === 'approved')
<div class="panel supply-steps"><h2>Send it</h2>
    <p>{{ $channel->label() }}. Download the order above and give it to {{ $o->supplier->name }}. This site sends nothing. Then press the button.@if($o->supplier->people()->exists()) Their own people can then see it here too.@endif</p>
    @if($approves)<form method="post" action="{{ $step('send') }}">@csrf<button class="primary">I have sent it to the supplier</button></form><form method="post" action="{{ $step('reopen') }}">@csrf<button>Take the approval back</button></form>@endif</div>
@endif
@if($o->isRunning() && $buys)
<div class="panel supply-steps"><h2>What the supplier says</h2>
    @if($o->status !== 'dispatched')<form method="post" action="{{ $step('confirm') }}">@csrf<div class="field-pair"><label>They promise it for (optional)<input type="date" name="expected_on" value="{{ old('expected_on', $o->expected_on?->toDateString()) }}"></label><label>Their order number (optional)<input name="their_number" maxlength="80" value="{{ old('their_number', $o->their_number) }}"></label></div><button>{{ $o->status === 'confirmed' ? 'Save' : 'They said yes' }}</button></form>@endif
    <form method="post" action="{{ $step('dispatch') }}">@csrf<label>Tracking number or link (optional)<input name="tracking" maxlength="200" value="{{ old('tracking', $o->tracking) }}"></label><button>{{ $o->status === 'dispatched' ? 'Save the tracking' : 'It is on its way' }}</button></form>
    <form method="post" action="{{ $step('arrived') }}">@csrf<button class="primary">{{ $o->ship_to === 'buyer' ? 'The buyer has it' : 'It is here' }}</button></form>
    @if($o->ship_to === 'buyer')<p class="muted">Your customer hears of the parcel when you mark the order as sent on its own page.</p>@endif
    @if($o->status !== 'dispatched')<form method="post" action="{{ $step('refused') }}">@csrf<label>Why they cannot do it<input name="why" maxlength="300" value="{{ old('why') }}"></label><button>They said no</button></form>@endif
</div>
@endif
@if($buys && ! $draft && $o->status !== 'refused')
<form class="panel" method="post" action="{{ route('admin.shop.supplier-orders.invoice', $o) }}">@csrf @method('PUT')<h2>Their bill</h2><p>Pay the supplier yourself. No money moves from this page. You can keep the bill itself with the papers on <a href="{{ route('admin.shop.suppliers.edit', $o->supplier_id) }}">their page</a>.</p>
    <div class="field-pair"><label>Number (optional)<input name="invoice_number" maxlength="80" value="{{ old('invoice_number', $o->invoice_number) }}"></label><label>Amount in {{ $o->currency }} (optional)<input name="invoice" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('invoice', $typed($o->invoice_minor)) }}"></label>
        <label>Date on the bill (optional)<input type="date" name="invoice_on" value="{{ old('invoice_on', $o->invoice_on?->toDateString()) }}"></label><label>I paid it on (empty: not yet)<input type="date" name="paid_on" value="{{ old('paid_on', $o->paid_on?->toDateString()) }}"></label></div>
    @if($o->invoice_minor !== null && $o->invoice_minor !== $o->costs())<p><strong>The bill is not what you approved ({{ $o->money($o->costs()) }}).</strong></p>@endif
    <button>Save</button></form>
@endif
@if($buys && $o->sent_at)
@php($open = $o->problem_at && ! $o->problem_solved_at)
<form class="panel" method="post" action="{{ route('admin.shop.supplier-orders.problem', $o) }}">@csrf<h2>{{ $open ? 'Solve the problem' : 'Something is wrong' }}</h2>@if($open)<input type="hidden" name="solved" value="1">@endif
    <label>{{ $open ? 'How it was solved' : 'What is wrong' }}<textarea name="problem" rows="2" maxlength="500" required>{{ old('problem') }}</textarea></label><button>Write it down</button></form>
@endif
@if($buys && in_array($o->status, ['draft', 'approved', 'sent', 'confirmed'], true))
<details class="panel"><summary>Cancel this supplier order</summary><form method="post" action="{{ $step('cancel') }}">@csrf<p>{{ $o->sent_at ? 'The supplier has it already. Tell them yourself.' : 'The supplier does not know of it.' }}</p><label>Why (optional)<input name="why" maxlength="300"></label><button>Cancel it</button></form></details>
@endif
@include('admin.shop.supply-history', ['events' => $o->events])
@endsection
