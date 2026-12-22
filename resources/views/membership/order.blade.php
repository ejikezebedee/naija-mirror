@extends('layouts.public')
@section('title', ($order->isPaid() ? 'Thank you' : 'Your order').' | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single" aria-labelledby="order-title">
    @if($order->isPaid())
        <h1 id="order-title">{{ $order->isGift() ? 'Thank you for the gift' : 'Welcome. You are a member' }}</h1>
        @if($order->isGift())<p>We are emailing {{ $order->quantity === 1 ? 'your friend a link' : 'each of your '.$order->quantity.' friends a link' }} to start.</p>
        @elseif(\App\Support\Members::current())<p>You are signed in, so everything kept for members is open to you now.</p>
        @else<p>Sign in with the email address you gave us to open everything kept for members.</p>@endif
    @else
        <h1 id="order-title">Check your order</h1>
        @if(session('payment'))<p role="status" class="notice">{{ session('payment') }}</p>@endif
    @endif
    <dl class="order-lines">
        <div><dt>{{ $order->isGift() ? 'Gift membership' : 'Membership' }}</dt><dd>{{ $order->plan->label() }}</dd></div>
        @if($order->isGift())<div><dt>Friends</dt><dd>{{ $order->quantity }}</dd></div><div><dt>For each friend</dt><dd>{{ \App\Support\Money::label(intdiv($order->amount_minor, max(1, $order->quantity)), $order->currency) }}</dd></div>@endif
        <div class="order-total"><dt>{{ $order->isPaid() ? 'Paid' : 'Total' }}</dt><dd>{{ $order->total() }}</dd></div>
    </dl>
    @if($order->isPaid())
        <p class="member-actions"><a class="member-join" href="{{ $order->isGift() ? route('home') : route('reader') }}">{{ $order->isGift() ? 'Back to the front page' : 'Go to my account' }}</a></p>
        @if(session('practice_links'))<div class="notice"><p>Practice: no email was sent. This is the link each friend would get.</p><ul>@foreach(session('practice_links') as $link)<li><a href="{{ $link }}">Open gift {{ $loop->iteration }}</a></li>@endforeach</ul></div>@endif
    @elseif($payUrl)
        <p>{{ $order->isGift() ? 'You pay once. The gift does not renew.' : 'It renews '.($order->plan === \App\Enums\MembershipPlan::Month ? 'every month' : 'every year').' until you stop it in My account.' }}</p>
        <p>You are charged in {{ $order->currency === 'NGN' ? 'naira' : 'US dollars' }}. If your card is in another currency, your bank changes the amount at its own rate.</p>
        @if($order->provider === 'paystack')<p>You pay on Paystack’s secure page. Your card number never reaches us.</p>@endif
        <p class="member-actions"><a class="member-join" href="{{ $payUrl }}" rel="nofollow">Pay {{ $order->total() }}</a><a class="member-gift" href="{{ $order->isGift() ? route('membership.gift') : route('membership') }}">Change the order</a></p>
    @else
        <p>This order cannot be paid now. <a href="{{ $order->isGift() ? route('membership.gift') : route('membership') }}">Start a new one</a>. If you already paid, do not pay again: we email you when it is confirmed. <a href="{{ route('contact') }}">Contact us</a> if you need help.</p>
    @endif
</section>
@endsection
