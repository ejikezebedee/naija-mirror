@extends('layouts.admin')
@section('title', 'Payments')
@section('content')
@php([$who, $M] = [auth()->user()->canAccess('shop.customers'), \App\Support\Money::class])
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.orders') }}">Orders</a></div><h1>Payments</h1>
    <p>{{ $gateway === null ? 'No payment company is connected, so nobody can pay now.' : ($gateway->key() === 'practice' ? 'Practice payments: no money moves.' : (app()->environment('production') ? 'Paystack is connected.' : 'Paystack is connected with a test key: no real money moves.')) }}
    @if($fees->isNotEmpty()) Paystack kept {{ $fees->map(fn ($minor, $code) => $M::label((int) $minor, $code))->join(', ', ' and ') }} in fees this month.@endif</p></div></div>
<section class="panel" aria-labelledby="pay-look"><h2 id="pay-look">To look at</h2>
    @if($toLookAt->isEmpty() && $refunds->isEmpty())<p>Nothing. Every payment and refund is in order.</p>@else
    <ul class="plain-list">
        @foreach($refunds as $r)<li><a href="{{ route('admin.shop.order', $r->order_id) }}#refunds"><u>Open order {{ $r->order->number() }}</u></a>: refund of {{ $r->amount() }}. {{ $r->problem === null ? $r->stateLabel().'.' : (\App\Models\ShopRefund::PROBLEMS[$r->problem] ?? $r->stateLabel()) }}</li>@endforeach
        @foreach($toLookAt as $p)<li><a href="{{ route('admin.shop.order', $p->order_id) }}#refunds"><u>Open order {{ $p->order->number() }}</u></a>, {{ $p->amount() }}:
            @if($p->problem){{ \App\Models\PaymentAttempt::PROBLEMS[$p->problem] ?? '' }}@endif
            @if($p->dispute === 'open')The buyer’s bank questions this payment. Answer in your Paystack account, under Disputes. If you give the money back here as well, you can lose it twice.@endif
            @if($p->state === \App\Models\PaymentAttempt::EXTRA)Paid twice. Open the order and give the second payment back.@endif</li>@endforeach
    </ul>@endif
</section>
<form method="post" action="{{ route('admin.shop.payments.find') }}" class="inline-form" role="search" aria-label="Payments">@csrf<label>Find a payment<input name="find" maxlength="255" value="{{ $find }}" placeholder="{{ $who ? 'Order number, Paystack number or email' : 'Order number or Paystack number' }}"></label><button>Find</button></form>
<nav class="filter shop-links" aria-label="Which payments">@foreach(\App\Http\Controllers\Admin\ShopPaymentController::SHOW as $key => $name)<a href="{{ route('admin.shop.payments', $key === 'all' ? [] : ['show' => $key]) }}" @if($show === $key && $find === '') aria-current="page" class="pill" @endif>{{ $name }}</a> @endforeach</nav>
<div class="panel table-scroll"><table><thead><tr><th scope="col">Order</th><th scope="col">When</th><th scope="col">Amount</th><th scope="col">How it stands</th><th scope="col">Way of paying</th><th scope="col">Fee</th><th scope="col">Paystack number</th></tr></thead><tbody>
@forelse($payments as $p)<tr><td><a href="{{ route('admin.shop.order', $p->order_id) }}">{{ $p->order->number() }}</a>@if($p->number > 1)<br><span class="muted">Try {{ $p->number }}</span>@endif</td><td>{{ ($p->paid_at ?? $p->created_at)->format('j M Y, H:i') }}</td>
    <td>{{ $p->amount() }}{{ $p->provider === 'practice' ? ' (practice, no money)' : '' }}@foreach($p->refunds->where('state', \App\Models\ShopRefund::DONE) as $r)<br><span class="muted">{{ $r->amount() }} given back</span>@endforeach</td>
    <td>{{ $p->stateLabel() }}</td><td>{{ $p->way() }}</td><td>{{ $p->fee_minor === null ? '' : $M::label($p->fee_minor, $p->currency) }}</td>
    <td>{{ $p->provider_id }}@unless($p->hasMoney() || $p->provider === 'practice' || Gate::denies('shop.refund'))<form method="post" action="{{ route('admin.shop.payments.check', $p) }}">@csrf<button>Ask Paystack now<span class="sr-only"> about order {{ $p->order->number() }}</span></button></form>@endunless</td></tr>
@empty<tr><td colspan="7">{{ $find !== '' ? 'No payment found.' : 'No payments yet.' }}</td></tr>@endforelse
</tbody></table>@if($find === ''){{ $payments->links() }}@endif</div>
<section class="panel" aria-labelledby="pay-limit"><h2 id="pay-limit">Who agrees to a refund</h2>
    @unless(\App\Services\Shop\Payments\Refunds::on())<p class="notice">Giving money back from this site is off, on the Shop page, until it has been tried with a Paystack test account. Until then, give it back in the Paystack account and write it down on the order.</p>@endunless
    @can('shop.refund-rules')
    <form method="post" action="{{ route('admin.shop.payments.limit') }}">@csrf @method('PUT')
        <p>{{ $limit === [] ? 'You agree to every refund yourself.' : 'Up to your limit, staff who may refund can do it alone. Above it, a second person has to agree. That holds for you too.' }} All refunds of one order count together.</p>
        <fieldset class="price-boxes"><legend>Limit for one person (empty = I agree to every refund in this currency)</legend>@include('admin.shop.money-boxes', ['name' => 'limit', 'at' => 'limit', 'prices' => $limit])</fieldset>
        <button class="primary">Save</button>
    </form>
    @else<p>{{ $limit === [] ? 'The owner agrees to every refund.' : 'Up to '.collect($limit)->map(fn ($minor, $code) => $M::label($minor, $code))->join(', ', ' or ').' for one order, one person is enough. Above that, a second person has to agree. In other currencies the owner agrees.' }}</p>@endcan
</section>
<section class="panel" aria-labelledby="pay-ways"><h2 id="pay-ways">Ways to pay</h2>
    <p><strong>Paystack: {{ $gateway?->key() === 'paystack' ? 'open' : 'not connected' }}.</strong> Buyers see there what your Paystack account offers, for example cards and bank transfer. You choose that in Paystack.</p>
    <p>These are closed. Buyers do not see them, and they need something from you before they can be built:</p>
    <ul class="plain-list">@foreach(\App\Services\Shop\Payments\Companies::CLOSED as $name => $needs)<li><strong>{{ $name }}</strong>. Closed. {{ $needs }}</li>@endforeach</ul>
</section>
@endsection
