@extends('layouts.public')
@section('title', 'Order for a company | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="wholesale-title">
    <p><a href="{{ route('shop.wholesale') }}">For companies</a></p>
    <h1 id="wholesale-title">Order, or ask for a price</h1>
    @include('shop.return-errors')
    <form method="post" action="{{ route('shop.wholesale.order') }}" data-once>@csrf
        @if($priced->isNotEmpty())
        <h2>Your prices</h2>
        <p>All sizes of a product count together. Delivery is added; you see everything before you pay.</p>
        @foreach($least as $code => $minor)<p><span>Smallest order:</span> <strong translate="no">{{ \App\Support\Money::label($minor, $code) }}</strong></p>@endforeach
        @foreach($priced as $product)@include('shop.wholesale-pieces', ['steps' => $steps[$product->id]])@endforeach
        @endif
        @if($others->isNotEmpty())
        <h2>{{ $priced->isEmpty() ? 'Products' : 'Other products' }}</h2>
        <p>You have no price for these yet. Write how many you need and ask us.</p>
        @foreach($others as $product)@include('shop.wholesale-pieces', ['steps' => null])@endforeach
        @endif
        <label for="wo-currency">Currency</label><select id="wo-currency" name="currency" required>@foreach($currencies as $code => $name)<option value="{{ $code }}" @selected(old('currency') === $code)>{{ $name }}</option>@endforeach</select>
        {{-- Ordering stands first: the Enter key presses the first button of a form. --}}
        @if($person->may_order && $priced->isNotEmpty())
        <h2>Order now</h2>
        @include('shop.wholesale-address')
        <button>Continue</button>
        <p class="muted">You check everything once more before you pay.</p>
        @endif
        <h2>Ask for a price</h2>
        <label for="wo-words">What we should know, for example a print or a date (optional)</label><textarea id="wo-words" name="words" rows="4" maxlength="2000">{{ old('words') }}</textarea>
        <button formaction="{{ route('shop.wholesale.quotes') }}" formnovalidate class="return-quiet">Ask for a price</button>
    </form>
</section>
@endsection
