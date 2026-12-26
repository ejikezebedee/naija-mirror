@extends('layouts.public')
@section('title', 'Send something back | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="return-title">
    <h1 id="return-title">Send something back</h1>
    <p>Order {{ $order->number() }}. Tell us what it is about. We look at it and write to you by email.</p>
    @include('shop.return-errors')
    @include('shop.return-rules')
    @if($lines->isEmpty())<p>You asked for everything in this order already. <a href="{{ route('shop.order', $order->uuid) }}">See how it stands</a>.</p>
    @else
    <form method="post" action="{{ route('shop.return', $order->uuid) }}" enctype="multipart/form-data" data-once>
        @csrf<input type="hidden" name="form" value="{{ old('form', $form) }}">
        @include('shop.return-pieces', ['all' => false])
        <label for="reason">Why?</label>
        <select id="reason" name="reason" required @error('reason') aria-invalid="true" @enderror><option value="">Choose</option>@foreach(\App\Models\ShopReturn::REASONS as $key => $label)<option value="{{ $key }}" @selected(old('reason') === $key)>{{ $label }}</option>@endforeach</select>
        <fieldset class="return-lines"><legend>What would you like?</legend>
            @foreach(\App\Models\ShopReturn::WISHES as $key => $label)<label class="check"><input type="radio" name="wish" value="{{ $key }}" required @checked(old('wish', 'money') === $key)> <span>{{ $label }}</span></label>@endforeach
        </fieldset>
        <label for="words">Anything we should know? (optional)</label>
        <textarea id="words" name="words" rows="5" maxlength="2000">{{ old('words') }}</textarea>
        @include('shop.photos')
        <button>Send</button>
    </form>
    @endif
    <p class="muted"><a href="{{ route('shop.order', $order->uuid) }}">Back to the order</a></p>
</section>
@endsection
