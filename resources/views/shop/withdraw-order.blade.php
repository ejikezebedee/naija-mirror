@extends('layouts.public')
@section('title', 'Withdraw from your order | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="withdraw-title">
    <h1 id="withdraw-title">Withdraw from order {{ $order->number() }}</h1>
    @include('shop.return-errors')
    @if($lines->isEmpty() && $before->isNotEmpty())<p>You do not have to give a reason. We confirm by email that we got it, and then write to you what happens next.</p>
    @elseif($lines->isEmpty())<p>You asked for everything in this order already. <a href="{{ route('shop.order', $order->uuid) }}">See how it stands</a>.</p>
    @else
    <p>You do not have to give a reason. We confirm by email that we got it, and then write to you what happens next.</p>
    <form method="post" action="{{ route('shop.order.withdraw', $order->uuid) }}" data-once>
        @csrf<input type="hidden" name="form" value="{{ old('form', $form) }}">
        @include('shop.return-pieces', ['all' => true, 'rules' => \App\Services\Shop\Returns\ReturnRules::all()])
        <button>Confirm withdrawal</button>
    </form>
    @endif
    @if($before->isNotEmpty())<h2>What you asked for before</h2>
    @foreach($before as $r)
    <p><a href="{{ route('shop.return.show', [$order->uuid, $r->uuid]) }}">{{ $r->number }}</a>: <span translate="no">{{ $r->items->map->label()->join('; ') }}</span>. {{ $r->said() }}</p>
    @if($r->newOrder)<p><a href="{{ route('shop.order.withdraw', $r->newOrder->uuid) }}">Withdraw from the order with your new pieces</a></p>
    @else<form method="post" action="{{ route('shop.return.withdraw', [$order->uuid, $r->uuid]) }}" data-once>@csrf<p>You can withdraw from these pieces instead.</p><button aria-label="Confirm withdrawal, {{ $r->number }}">Confirm withdrawal</button></form>@endif
    @endforeach
    @endif
    <p class="muted"><a href="{{ route('shop.order', $order->uuid) }}">Back to the order</a></p>
</section>
@endsection
