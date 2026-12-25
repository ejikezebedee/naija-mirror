@extends('layouts.public')
@section('title', 'Partners | Shop | '.config('app.name'))
@section('description', 'Send readers to the shop of '.config('app.name').' with your own link and get a commission.')
@section('canonical', route('shop.partners'))
@section('robots', \App\Support\Robots::for($open))
@section('content')
@php($money = \App\Support\Money::class)
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('shop') }}">Shop</a> / Partners</nav>
<header class="room-title"><h1>Partners</h1></header>
<div class="shop-text">
@if($errors->any())<div role="alert" class="notice"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if($open)
<p>Tell people about our shop with your own link. When someone buys after opening it, you get {{ $rules['rate'] / 100 }}% of the price of the products, after discounts and without delivery.</p>
<ul>
    @if($rules['days'] > 0)<li>A commission waits {{ $rules['days'] }} days, in case the buyer gets a refund. Then we approve it and pay you.</li>@endif
    @if($rules['least'])<li>We pay from {{ collect($rules['least'])->map(fn ($minor, $code) => $money::label($minor, $code))->join(', ', ' or ') }} on.</li>@endif
    <li>Say openly, next to your link, that you earn from it.</li>
    <li>You see how many people opened your link and what you earned. You never see who bought.</li>
</ul>
@if($rules['terms'])<h2>Terms</h2><p>{!! nl2br(e($rules['terms'])) !!}</p>@endif
@else<p>The programme is closed now. You still see what you earned.</p>@endif
@if($partner)
    <h2>Your page</h2>
    @if($partner->status === 'asked')<p role="status">Thank you. We will look at it and write to you.</p>
    @elseif($partner->status === 'active')
    <p>Your link: <a href="{{ $partner->link() }}">{{ $partner->link() }}</a></p>
    @if($rules['discount'])<p>Your code: <strong>{{ $partner->code }}</strong></p>@endif
    @else<p>Your link does not count now. Questions? <a href="{{ route('contact') }}">Write to us</a>.</p>@endif
    <p>Your link was opened {{ $partner->visits }} times.</p>
    @if($commissions->isNotEmpty())
    <div class="table-scroll" tabindex="0" role="region" aria-label="Your commissions"><table><caption>Your commissions</caption><thead><tr><th scope="col">Day</th><th scope="col">Price of the products</th><th scope="col">Commission</th><th scope="col">State</th></tr></thead><tbody>
    @foreach($commissions as $c)<tr><td>{{ $c->created_at?->format('j M Y') }}</td><td>{{ $money::label($c->base_minor, $c->currency) }}</td><td>{{ $money::label($c->amount_minor, $c->currency) }}</td><td>{{ \App\Models\AffiliateCommission::LABELS[$c->status] }}</td></tr>@endforeach
    </tbody></table></div>
    @endif
    @if($payouts->isNotEmpty())<h3>What we paid you</h3><ul>@foreach($payouts as $payout)<li>{{ $money::label($payout->amount_minor, $payout->currency) }} on {{ $payout->paid_on->format('j F Y') }}. {{ $payout->note }}</li>@endforeach</ul>@endif
@elseif($signedIn)
    <form class="member-form" method="post" action="{{ route('shop.partners.join') }}">@csrf
        <h2>Become a partner</h2>
        <label for="pa-name">Your name, or the name of your page</label><input id="pa-name" name="name" required maxlength="80" autocomplete="name" value="{{ old('name') }}">
        <label for="pa-email">Email address you signed in with</label><input id="pa-email" type="email" name="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}">
        <label for="pa-about">Where will you share your link?</label><textarea id="pa-about" name="about" rows="4" required minlength="10" maxlength="1000">{{ old('about') }}</textarea>
        <label class="check"><input type="checkbox" name="agree" value="1" required> I will say openly that I earn from the link{{ $rules['terms'] ? ', and I accept the terms above' : '' }}.</label>
        <p class="muted">We keep your name, address and answer encrypted or with your account. <a href="{{ route('privacy') }}#shop">Privacy</a></p>
        <button>Ask to become a partner</button>
    </form>
@else<p><a class="buy-button" href="{{ route('reader') }}">Sign in to become a partner</a></p>@endif
</div>
@endsection
