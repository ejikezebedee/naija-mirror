@extends('layouts.public')
@section('title', 'Withdraw from an order | '.config('app.name'))
@if($step !== 'type')@section('robots', 'noindex,nofollow')@endif
@section('content')
<section class="member-form member-single returns" aria-labelledby="withdraw-title">
@if($step === 'done')
    <h1 id="withdraw-title">Thank you</h1>
    <p role="status">If this number and this email address belong to an order, we got your withdrawal and send a confirmation to that address now.</p>
    <p>No email after some minutes? Look at the number on your receipt and try again, or <a href="{{ route('contact') }}">contact us</a>.</p>
@elseif($step === 'confirm')
    <h1 id="withdraw-title">Is this right?</h1>
    <dl class="order-lines"><div><dt>Order</dt><dd>{{ $number }}</dd></div><div><dt>Email address</dt><dd class="long">{{ $email }}</dd></div></dl>
    <p>You withdraw from the whole order. We confirm it by email.</p>
    <form method="post" action="{{ route('shop.withdraw.confirm') }}" data-once>@csrf
        <input type="hidden" name="form" value="{{ $form }}"><input type="hidden" name="number" value="{{ $number }}"><input type="hidden" name="email" value="{{ $email }}">
        <button>Confirm withdrawal</button>
    </form>
    <p><a href="{{ route('shop.withdraw') }}">Change something</a></p>
@else
    <h1 id="withdraw-title">Withdraw from an order</h1>
    @include('shop.return-errors')
    <p>Here you tell us that you do not want something you bought in our shop. You do not have to give a reason. For only a part of your order, open the link in your receipt and choose “Withdraw from this order”.</p>
    <form method="post" action="{{ route('shop.withdraw.check') }}">@csrf
        <label for="number">Order number</label><input id="number" name="number" required maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" value="{{ old('number') }}" aria-describedby="number-help" @error('number') aria-invalid="true" @enderror>
        <p class="muted" id="number-help">It is at the end of your receipt: eight letters and numbers.</p>
        <label for="email">Email address you ordered with</label><input id="email" name="email" type="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}" @error('email') aria-invalid="true" @enderror>
        <button>Go on</button>
    </form>
@endif
</section>
@endsection
