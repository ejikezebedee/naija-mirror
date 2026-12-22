@extends('layouts.public')
@php($open = \App\Support\Members::open())
@php($mine = \App\Support\Members::current())
@section('title', 'Membership | '.config('app.name'))
@section('description', \App\Support\Members::intro())
@section('canonical', route('membership'))
@section('robots', \App\Support\Robots::for($open))
@section('content')
<div class="member-page">
    <div class="member-words">
        <h1>{{ \App\Support\Members::headline() }}</h1>
        <p class="standfirst">{{ \App\Support\Members::intro() }}</p>
        <ul class="member-benefits">@foreach(\App\Support\Members::benefits() as $benefit)<li>{{ $benefit }}</li>@endforeach</ul>
        @include('partials.member-photo')
    </div>
    @if($mine)
        <section class="member-form"><h2>You are a member</h2><p>Your membership runs until {{ $mine->ends_at->format('j F Y') }}.</p>
            <p class="member-actions"><a class="member-join" href="{{ route('reader') }}">See my account</a>@if($open)<a class="member-gift" href="{{ route('membership.gift') }}">Give it to a friend</a>@endif</p></section>
    @elseif($open)
        <form class="member-form" method="post" action="{{ route('membership.join') }}">
            @csrf
            <h2>Become a member</h2>
            @include('membership.errors')
            @include('membership.plans', ['legend' => 'How would you like to pay?'])
            <label for="member-email">Your email address</label>
            <input id="member-email" type="email" name="email" value="{{ old('email') }}" maxlength="255" autocomplete="email" required aria-describedby="member-email-note">
            <p class="muted" id="member-email-note">You sign in with this address. We send a code, so there is no password.</p>
            <button type="submit">Continue to payment</button>
            <p class="muted">It renews until you stop it, in My account. We keep your address for your membership only. <a href="{{ route('privacy') }}">Privacy</a></p>
            <p><a href="{{ route('reader') }}">Already a member? Sign in</a> · <a href="{{ route('membership.gift') }}">Give it to a friend</a></p>
        </form>
    @else
        <section class="member-form"><h2>Opening soon</h2><p>You cannot join yet. The Mirror briefing will tell you when you can.</p>
            <p class="member-actions"><a class="member-join" href="#newsletter">Get the briefing</a></p></section>
    @endif
</div>
@endsection
