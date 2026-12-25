{{-- Part of an order's page: its payments, what was given back, and giving money back. $order, $money = may see amounts. --}}
@php([$ready, $may] = [\App\Services\Shop\Payments\Attempts::ready(), auth()->user()->canAccess('shop.refund')])
@php($decides = $may || auth()->user()->canAccess('shop.refund-approve'))
@php($tries = $ready ? app(\App\Services\Shop\Payments\Attempts::class)->of($order)->load('refunds') : collect())
@php($refunds = $ready && ($money || $decides) ? $order->refunds()->with(['asker:id,name', 'decider:id,name'])->get() : collect())
<div id="refunds"></div>
@if($money && $tries->isNotEmpty())
<div class="panel table-scroll"><h2>Payments</h2>
    <table><thead><tr><th scope="col">When</th><th scope="col">Amount</th><th scope="col">How it stands</th><th scope="col">Way of paying</th><th scope="col">Paystack number</th></tr></thead><tbody>
    @foreach($tries as $p)<tr><td>{{ ($p->paid_at ?? $p->created_at)->format('j M Y, H:i') }}</td><td>{{ $p->amount() }}</td><td>{{ $p->stateLabel() }}@if($p->problem)<br><strong>{{ \App\Models\PaymentAttempt::PROBLEMS[$p->problem] ?? '' }}</strong>@endif @if($p->dispute === 'open')<br><strong>The buyer’s bank questions this payment. Answer in your Paystack account before you give anything back.</strong>@endif</td><td>{{ $p->way() }}</td><td>{{ $p->provider_id }}</td></tr>@endforeach
    </tbody></table>
</div>
@endif
@foreach($refunds as $r)
<div class="panel"><h2>Refund{{ $money ? ' of '.$r->amount() : '' }}: {{ mb_strtolower($r->stateLabel()) }}</h2>
    <p>@if($r->by_hand)Written down by {{ $r->asker->name ?? 'somebody who left' }} on {{ $r->created_at->format('j F Y, H:i') }}. The money went back in the Paystack account.@else Asked by {{ $r->asker->name ?? 'somebody who left' }} on {{ $r->created_at->format('j F Y, H:i') }}.@if($r->decider) {{ $r->state === \App\Models\ShopRefund::DECLINED ? 'Said no: ' : 'Sent by ' }}{{ $r->decider->name }}.@endif @endif
    @if($r->extra) This is the payment that came twice; the order stays as it is.@endif</p>
    @if($r->reason)<p class="preserve">Why: {{ $r->reason }}</p>@endif
    @if($r->problem)<p class="notice">{{ \App\Models\ShopRefund::PROBLEMS[$r->problem] ?? '' }}</p>@endif
    @if($decides && in_array($r->state, \App\Models\ShopRefund::ON_ITS_WAY, true))
        <p class="muted">Its number at Paystack: {{ $r->reference() }}</p>
        <form method="post" action="{{ route('admin.shop.refunds.check', $r) }}">@csrf<button>Ask Paystack about it</button></form>
        @if($r->isStuck() && auth()->user()->canAccess('shop.refund-rules'))
        <details @if($errors->has('went')) open @endif><summary>I looked in my Paystack account and want to close this</summary>
            <p>No money moves here. Say what you saw there.</p>
            <form method="post" action="{{ route('admin.shop.refunds.close', $r) }}">@csrf
                <label>How much went back, in {{ \App\Support\Money::WORLD[$r->currency] ?? $r->currency }} (empty = {{ $r->amount() }})<input name="amount" inputmode="decimal" maxlength="20" autocomplete="off"></label>
                <button name="went" value="yes">This money went back</button> <button name="went" value="no">Nothing went back</button>
            </form>
        </details>@endif
    @endif
    @if($decides && $r->canBeSent())
        @php($no = app(\App\Services\Shop\Payments\Refunds::class)->whyNot($r, auth()->user()))
        @if($no)<p class="notice">{{ $no }}</p>@else
        <p>This moves real money and cannot be undone.</p>
        <form method="post" action="{{ route('admin.shop.refunds.send', $r) }}">@csrf<button class="primary">Give {{ $money ? $r->amount() : 'the money' }} back now</button></form>@endif
        @if($r->state === \App\Models\ShopRefund::ASKED)<form method="post" action="{{ route('admin.shop.refunds.decline', $r) }}">@csrf<button>No, do not give it back</button></form>@endif
    @endif
</div>
@endforeach
@php($open = $refunds->whereIn('state', [\App\Models\ShopRefund::ASKED, ...\App\Models\ShopRefund::ON_ITS_WAY])->where('extra', false))
@if($open->isNotEmpty() && $order->toSend())<p class="notice">A refund of this order is not finished. Think before you send the parcel.</p>@endif
@if($may && \App\Services\Shop\Payments\Refunds::on())
@foreach($tries->filter(fn ($p) => $p->left() > 0 && ($order->isPaid() || $p->state === \App\Models\PaymentAttempt::EXTRA)) as $p)
@php($twice = $p->state === \App\Models\PaymentAttempt::EXTRA)
<details class="panel" @if($errors->hasAny(['refund', 'amount', 'reason'])) open @endif><summary>{{ $twice ? 'Give the second payment back' : 'Refund this order' }}</summary>
    <p>Paystack sends the money back to the card or account the buyer paid with. First you write it down here. Money moves only when somebody presses the button after that.</p>
    <form method="post" action="{{ route('admin.shop.refunds.ask', $order) }}">@csrf
        <input type="hidden" name="key" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="payment" value="{{ $p->id }}">
        <label>How much, in {{ \App\Support\Money::WORLD[$p->currency] ?? $p->currency }} (empty = everything{{ $money ? ', '.\App\Support\Money::label($p->left(), $p->currency) : '' }})<input name="amount" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('amount') }}"></label>
        @error('amount')<p class="error">{{ $message }}</p>@enderror
        <label>Why (only staff see it; write no names)<input name="reason" required maxlength="200" value="{{ old('reason') }}"></label>
        @error('reason')<p class="error">{{ $message }}</p>@enderror
        @if(! $twice && $order->needs_delivery && \App\Services\Shop\Stock::hasBook() && Gate::allows('shop.stock'))<label class="check"><input type="checkbox" name="put_back" value="1"> When everything is given back, put the pieces back into the stock: they are here and can be sold</label>@endif
        <button>Ask for this refund</button>
    </form>
</details>
@endforeach
@endif
@if($may)
@foreach($tries->isEmpty() ? [null] : $tries->filter(fn ($p) => $p->left() > 0) as $p)
@php($twice = $p?->state === \App\Models\PaymentAttempt::EXTRA)
@if($order->isPaid() || $twice)
<details class="panel"><summary>{{ $twice ? 'I gave the second payment back in my Paystack account already' : (\App\Services\Shop\Payments\Refunds::on() && $p !== null ? 'I gave it back in my Paystack account already' : 'Refund this order') }}</summary>
    <p>First give the money back in your Paystack account. Then record it here. No money moves from this page, and the buyer gets no email from us. {{ $twice ? 'The order stays as it is.' : 'When everything is given back, the downloads of this order close.' }}</p>
    <form method="post" action="{{ route('admin.shop.order.refunded', $order) }}">@csrf @if($p !== null)<input type="hidden" name="payment" value="{{ $p->id }}">@if($p->provider_id && $money)<p>Paystack number of this payment: {{ $p->provider_id }}</p>@endif<label>How much, in {{ \App\Support\Money::WORLD[$order->currency] ?? $order->currency }} (empty = everything that is left)<input name="amount" inputmode="decimal" maxlength="20" autocomplete="off"></label>@endif @if(! $twice && $order->needs_delivery && \App\Services\Shop\Stock::hasBook() && Gate::allows('shop.stock'))<label class="check"><input type="checkbox" name="put_back" value="1"> Put the pieces back into the stock: they are here and can be sold</label>@endif<button>I refunded it at Paystack</button></form>
</details>
@endif
@endforeach
@endif
