@extends('layouts.public')
@section('title', 'Offer '.$quote->number().' | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="wholesale-title">
    <p><a href="{{ route('shop.wholesale') }}">For companies</a></p>
    <h1 id="wholesale-title"><span>Offer</span> <span translate="no">{{ $quote->number() }}</span></h1>
    @include('shop.return-errors')
    <p><strong>{{ $quote->said() }}</strong></p>
    @if($quote->answer)<p class="preserve">{{ $quote->answer }}</p>@endif
    <dl class="order-lines">@foreach($quote->lines as $line)<div><dt translate="no">{{ $line->name }}{{ $line->option === null ? '' : ', '.$line->option }} × {{ $line->quantity }}</dt><dd>@if($line->unit_minor !== null)<span translate="no">{{ \App\Support\Money::label($line->unit_minor, $quote->currency) }}</span> <span>for each</span>@endif</dd></div>@endforeach
    @if($sum !== null)<div><dt>Products</dt><dd translate="no">{{ \App\Support\Money::label($sum, $quote->currency) }}</dd></div>@endif</dl>
    @if($quote->words)<h2>What you wrote</h2><p class="preserve" translate="no">{{ $quote->words }}</p>@endif
    @if($quote->live() !== null)
        <p><a href="{{ route('shop.order', $quote->order->uuid) }}">Open the order</a></p>
    @elseif($quote->canBeOrdered())
        <p>This price is for one piece, and until the end of {{ $quote->valid_until->format('j F Y') }}. Delivery is added; you see everything before you pay.</p>
        @if($person->may_order)
        <form method="post" action="{{ route('shop.wholesale.quote.accept', $quote->uuid) }}" data-once>@csrf
            <h2>Order now</h2>
            @include('shop.wholesale-address')
            <button>Continue</button>
            <p class="muted">You check everything once more before you pay.</p>
        </form>
        @else<p>Somebody in your company who may order can accept it.</p>@endif
    @endif
</section>
@endsection
