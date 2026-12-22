@extends('layouts.public')
@section('title', 'Your gift | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single" aria-labelledby="start-title">
    @if($gift->canBeOpened())
        <h1 id="start-title">{{ $gift->order->gift['from'] }} gave you a membership</h1>
        @if($gift->order->gift['note'] !== '')<blockquote class="preserve">{{ $gift->order->gift['note'] }}</blockquote>@endif
        <p>{{ $gift->plan->label() }}, already paid for. You will not be charged, and it does not renew.</p>
        <ul class="member-benefits">@foreach(\App\Support\Members::benefits() as $benefit)<li>{{ $benefit }}</li>@endforeach</ul>
        <form method="post" action="{{ route('membership.gift.start', $token) }}">@csrf<button type="submit">Start my membership</button></form>
    @elseif($gift->redeemed_at)
        <h1 id="start-title">This gift has been started</h1>
        <p>Sign in with the email address it was sent to. We will email you a code.</p>
        <p class="member-actions"><a class="member-join" href="{{ route('reader') }}">Sign in</a></p>
    @else
        <h1 id="start-title">This gift has run out</h1>
        <p>It could be started until {{ $gift->expires_at->format('j F Y') }}. <a href="{{ route('contact') }}">Contact us</a> if you need help.</p>
    @endif
</section>
@endsection
