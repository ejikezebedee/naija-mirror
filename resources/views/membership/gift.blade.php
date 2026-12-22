@extends('layouts.public')
@section('title', 'Give a membership | '.config('app.name'))
@section('description', 'Give friends a membership of The Naija Mirror. They get an email with a link to start.')
@section('canonical', route('membership.gift'))
@section('robots', \App\Support\Robots::for(true))
@section('content')
<div class="member-page">
    <div class="member-words">
        <h1>Give the Mirror to a friend</h1>
        <p class="standfirst">You pay once. Your friend gets an email with a link to start, and is never charged.</p>
        <ul class="member-benefits">@foreach(\App\Support\Members::benefits() as $benefit)<li>{{ $benefit }}</li>@endforeach</ul>
        @include('partials.member-photo')
    </div>
    <form class="member-form" method="post" action="{{ route('membership.gift.give') }}" data-gift-form>
        @csrf
        <h2>Your gift</h2>
        @include('membership.errors')
        <label for="gift-friends">Your friends’ email addresses</label>
        <textarea id="gift-friends" name="friends" rows="3" maxlength="3000" required aria-describedby="gift-friends-note">{{ old('friends') }}</textarea>
        <p class="muted" id="gift-friends-note">One on each line, up to {{ $max }}.</p>
        @include('membership.plans', ['legend' => 'How long, for each friend?'])
        <label for="gift-from">Your name</label>
        <input id="gift-from" name="from" value="{{ old('from') }}" maxlength="60" autocomplete="name" required>
        <label for="gift-note">A message for them (optional)</label>
        <textarea id="gift-note" name="note" rows="3" maxlength="500">{{ old('note') }}</textarea>
        <label for="gift-email">Your email address, for the receipt</label>
        <input id="gift-email" type="email" name="email" value="{{ old('email') }}" maxlength="255" autocomplete="email" required>
        <p class="gift-total" data-gift-total aria-live="polite" hidden></p>
        <button type="submit">Continue to payment</button>
        <p class="muted">The gift does not renew. We use these addresses only for the gift. <a href="{{ route('privacy') }}">Privacy</a></p>
    </form>
</div>
@endsection
