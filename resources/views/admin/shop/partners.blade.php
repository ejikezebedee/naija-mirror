@extends('layouts.admin')
@section('title', 'Partners')
@section('content')
@php($money = \App\Support\Money::class)
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Partners</h1><p>People who send buyers to the shop with their own link, for a commission. The site only counts. You approve each commission, pay it yourself, and then write the payment down here.</p></div></div>
@include('admin.shop.marketing-links')
@unless($open)<div class="notice">Closed. Nobody can become a partner, and no commission is counted.@unless(\App\Support\ShopSwitch::Partners->isOn()) The partners are also switched off on the Shop page.@endunless</div>@endunless
<form class="panel" method="post" action="{{ route('admin.shop.partners.update') }}">@csrf @method('PUT')
    <h2>Your rules</h2>
    <div class="field-pair"><label>Commission in percent of the products’ price (empty = closed)<input name="rate" inputmode="decimal" maxlength="6" autocomplete="off" value="{{ old('rate', $rules['rate'] === null ? '' : $rules['rate'] / 100) }}"></label>
    <label>How many days a commission waits before you can approve it<input type="number" name="days" min="0" max="365" inputmode="numeric" value="{{ old('days', $rules['rate'] === null ? '' : $rules['days']) }}"></label></div>
    <fieldset class="price-boxes"><legend>Smallest payment to a partner (optional)</legend>@include('admin.shop.money-boxes', ['name' => 'least', 'at' => 'least', 'prices' => $rules['least']])</fieldset>
    <label>What a partner’s buyers get<select name="discount"><option value="">Nothing</option>@foreach($discounts as $id => $name)<option value="{{ $id }}" @selected((int) old('discount', $rules['discount']) === $id)>{{ $name }}</option>@endforeach</select></label>
    <label>Your terms for partners, in your own words<textarea name="terms" rows="6" maxlength="5000">{{ old('terms', $rules['terms']) }}</textarea></label>
    <p class="muted">Partners must say openly that they earn from a link. Ask your adviser about tax and about the terms.</p>
    <button class="primary">Save</button>
</form>
@foreach($partners as $p)
<section class="panel" aria-labelledby="partner-{{ $p->id }}"><h2 id="partner-{{ $p->id }}">{{ $p->name ?? 'Deleted account' }}</h2>
    <p>{{ ['asked' => 'Asked to be a partner', 'active' => 'Partner', 'refused' => 'Refused', 'stopped' => 'Stopped'][$p->status] }}. Code {{ $p->code }}. Link opened {{ $p->visits }} times, {{ $p->commissions_count }} orders.</p>
    @if($p->email)<p><a href="mailto:{{ $p->email }}">{{ $p->email }}</a></p>@endif
    @if($p->about)<p>{!! nl2br(e($p->about)) !!}</p>@endif
    @if($p->email)<form method="post" action="{{ route('admin.shop.partners.decide', $p) }}">@csrf @method('PUT')
        @if($p->status !== 'active')<button class="primary" name="do" value="active">Accept<span class="sr"> {{ $p->name }}</span></button>@endif
        @if($p->status === 'asked')<button name="do" value="refused">Refuse<span class="sr"> {{ $p->name }}</span></button>@elseif($p->status === 'active')<button name="do" value="stopped">Stop<span class="sr"> {{ $p->name }}</span></button>@endif</form>@endif
    @foreach($p->owed() as $code => $minor)
    @if($minor < 0)<p>{{ $money::label(-$minor, $code) }} too much was paid, because orders were refunded later. It comes off the next payment.</p>
    @elseif($minor > 0)<details><summary>You owe {{ $money::label($minor, $code) }}</summary>
        <form method="post" action="{{ route('admin.shop.partners.paid', $p) }}">@csrf <input type="hidden" name="currency" value="{{ $code }}"><input type="hidden" name="amount" value="{{ $minor }}">
            <label>Day you paid it<input type="date" name="paid_on" required value="{{ now()->toDateString() }}"></label>
            <label>Your note, for example the number of the transfer (the partner can read it)<input name="note" maxlength="200"></label>
            <label class="check"><input type="checkbox" name="sure" value="1" required> I paid {{ $money::label($minor, $code) }} myself. The site does not send money.</label>
            <button>Write it down</button></form></details>@endif
    @endforeach
    @if($p->payouts->isNotEmpty())<ul class="plain-list">@foreach($p->payouts as $payout)<li>Paid {{ $money::label($payout->amount_minor, $payout->currency) }} on {{ $payout->paid_on->format('j M Y') }}. {{ $payout->note }}</li>@endforeach</ul>@endif
</section>
@endforeach
<div class="panel table-scroll"><table><caption>Commissions</caption><thead><tr><th scope="col">Partner</th><th scope="col">Order</th><th scope="col">Commission</th><th scope="col">State</th><th scope="col">Decide</th></tr></thead><tbody>
@forelse($commissions as $c)<tr><td>{{ $c->partner?->name ?? $c->partner?->code }}</td><td><a href="{{ route('admin.shop.order', $c->order_id) }}">{{ $c->order?->number() }}</a></td>
<td>{{ $money::label($c->amount_minor, $c->currency) }}<br><span class="muted">{{ $c->rate / 100 }}% of {{ $money::label($c->base_minor, $c->currency) }}</span></td>
<td>{{ \App\Models\AffiliateCommission::LABELS[$c->status] }}@if($c->status === 'waiting' && ! $c->isDue()) until {{ $c->due_at->format('j M Y') }}@endif</td>
<td>@if($c->status === 'waiting')<form method="post" action="{{ route('admin.shop.commissions.decide', $c) }}">@csrf @method('PUT') @if($c->isDue())<button class="primary" name="do" value="approve">Approve<span class="sr"> order {{ $c->order?->number() }}</span></button>@endif <button name="do" value="refuse">Refuse<span class="sr"> order {{ $c->order?->number() }}</span></button></form>@endif</td></tr>
@empty<tr><td colspan="5">No commissions yet.</td></tr>@endforelse
</tbody></table></div>
{{ $commissions->links() }}
@endsection
