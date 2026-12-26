@extends('layouts.admin')
@section('title', 'Offer '.$quote->number())
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.wholesale') }}">Companies</a> / <a href="{{ route('admin.shop.company', $quote->company) }}">{{ $quote->company->name }}</a></div><h1>Offer {{ $quote->number() }}</h1>
<p>Asked on {{ $quote->created_at->format('j F Y') }}{{ $quote->person ? ' by '.$quote->person->name : '' }}. {{ ['asked' => 'It waits for your price.', 'offered' => $quote->isOver() ? 'Your offer is over.' : 'You made an offer.', 'refused' => 'You refused it.', 'ordered' => 'They ordered it.'][$quote->state()] }}@if($quote->status !== $quote->state()) Nobody paid their order in time. They can order again while your offer lasts, or you make a new one.@endif</p></div></div>
@if($quote->words)<div class="panel"><h2>What they wrote</h2><p class="preserve">{{ $quote->words }}</p></div>@endif
@if($quote->order)<div class="panel"><p><a href="{{ route('admin.shop.order', $quote->order) }}">Order {{ $quote->order->number() }}</a>, {{ $quote->order->total() }}</p></div>@endif
@php($fixed = $quote->state() === 'ordered')
<form class="panel" method="post" action="{{ route('admin.shop.quote.offer', $quote) }}">@csrf @method('PUT')<h2>Your offer</h2><p>In {{ \App\Support\Money::WORLD[$quote->currency] ?? $quote->currency }}. Delivery is added with your usual prices.</p>
<div class="table-scroll"><table><thead><tr><th scope="col">Product</th><th scope="col">Pieces</th><th scope="col">Price of one piece</th></tr></thead><tbody>
@foreach($quote->lines as $line)<tr><td>{{ $line->name }}{{ $line->option === null ? '' : ', '.$line->option }}</td><td>{{ $line->quantity }}</td><td><input type="text" inputmode="decimal" name="prices[{{ $line->id }}]" maxlength="20" autocomplete="off" aria-label="Price of one {{ $line->name }} {{ $line->option }}" value="{{ old('prices.'.$line->id, $line->unit_minor === null ? '' : number_format($line->unit_minor / 100, 2, '.', '')) }}" @disabled($fixed)></td></tr>@endforeach
</tbody></table></div>
@unless($fixed)
<label>Last day of the offer<input type="date" name="valid_until" min="{{ now()->toDateString() }}" value="{{ old('valid_until', $quote->valid_until?->toDateString()) }}"></label>
<label>What you write to them<textarea name="answer" rows="4" maxlength="2000">{{ old('answer', $quote->answer) }}</textarea></label>
<button class="primary" name="do" value="offer">Send this offer</button> <button name="do" value="refuse">Refuse</button>
<p class="muted">They get an email either way.</p>
@endunless
</form>
@endsection
