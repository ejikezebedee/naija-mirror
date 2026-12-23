@extends('layouts.public')
@section('title', 'Practice payment | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single" aria-labelledby="practice-title">
    <h1 id="practice-title">Practice payment</h1>
    <p>This stands in for the payment company’s page. No money moves, and it cannot run on the live site.</p>
    <dl class="order-lines"><div class="order-total"><dt>Total</dt><dd>{{ $order->total() }}</dd></div></dl>
    <form method="post" action="{{ url()->full() }}">@csrf<button type="submit">Pretend to pay {{ $order->total() }}</button></form>
    <p><a href="{{ route('membership.order', $order->uuid) }}">Go back without paying</a></p>
</section>
@endsection
