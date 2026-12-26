@extends('layouts.public')
@section('title', 'Write to us | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="question-title">
    <h1 id="question-title">Write to us</h1>
    <p>About {{ $return ? 'your return '.$return->number.' of ' : '' }}order {{ $order->number() }}. We answer to the email address of this order.</p>
    @include('shop.return-errors')
    <form method="post" action="{{ route('shop.order.question', $order->uuid) }}" enctype="multipart/form-data" data-once>
        @csrf<input type="hidden" name="form" value="{{ old('form', $form) }}">@if($return)<input type="hidden" name="return" value="{{ $return->number }}">@endif
        <label for="subject">What is it about?</label><input id="subject" name="subject" required minlength="3" maxlength="160" value="{{ old('subject') }}">
        <label for="message">Your message</label><textarea id="message" name="message" rows="7" required maxlength="5000">{{ old('message') }}</textarea>
        @include('shop.photos')
        <button>Send</button>
    </form>
    <p class="muted"><a href="{{ route('shop.order', $order->uuid) }}">Back to the order</a></p>
</section>
@endsection
