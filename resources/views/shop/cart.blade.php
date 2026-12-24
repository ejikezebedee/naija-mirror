@extends('layouts.public')
@section('title', 'Your cart | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
@php($money = \App\Support\Money::class)
@php($shop = \App\Support\Shop::class)
<header class="room-title" data-cart-count="{{ (int) $lines->sum('quantity') }}" data-cart-minutes="{{ (int) config('session.lifetime') }}"><h1>Your cart</h1></header>
@if(session('added'))<p role="status" class="notice cart-added">{{ session('added') }} is in your cart. <a href="{{ route('shop') }}">Keep shopping</a></p>@endif
@if(session('missing'))<p role="status" class="notice">{{ session('missing') }}</p>@endif
@if($changed)<p role="status" class="notice">Your cart has changed since you filled it: something is no longer for sale, or fewer are left. Check it before you pay.</p>@endif
@if($errors->any())<div role="alert" class="notice"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if($lines->isEmpty())
    <p class="room-empty">Your cart is empty. <a href="{{ route('shop') }}">Go to the shop</a></p>
@else
@php($products = $lines->pluck('product'))
<div class="cart-page price-choice">
    <section aria-label="What you are buying">
        <form method="post" action="{{ route('shop.cart.update') }}" data-cart-lines>
            <p class="cart-said" role="status" data-cart-said></p>
            @csrf @method('PUT')
            {{-- Enter in a quantity box presses the first button of a form: this one, not somebody's "Remove". --}}
            <button class="sr-only" tabindex="-1" aria-hidden="true">Update</button>
            <ul class="cart-lines">
            @foreach($lines as $key => $line)
                @php($product = $line['product'])
                <li>
                    <a class="product-picture" href="{{ $product->url() }}" tabindex="-1" aria-hidden="true">@if($line['artwork'])<img class="own-picture" src="{{ route('studio.approved', [$line['artwork']->uuid, $line['artwork']->sides()[0]]) }}" width="110" height="110" alt="">@elseif($product->media?->isPublic())<img src="{{ $product->media->url(480) }}" width="110" height="110" alt="" loading="lazy">@else<span class="product-blank"></span>@endif</a>
                    <div>
                        <h2><a href="{{ $product->url() }}">{{ $product->name }}</a></h2>
                        @if($line['artwork'])<p>Your own design: {{ mb_strtolower(collect($line['artwork']->sides())->map(fn ($s) => \App\Services\Studio\DesignContent::SIDES[$s] ?? $s)->join(', ', ' and ')) }}</p>@endif
                        @if($line['option'])<p>Size {{ $line['option'] }}</p>@endif
                        @if($line['later'])<p class="notice product-later"><strong>{{ \App\Models\Product::LATER[$product->later()['kind']] }}{{ $line['later'] < $line['quantity'] ? ' ('.$line['later'].' of '.$line['quantity'].')' : '' }}.</strong> {{ $product->later()['note'] }} You pay now.</p>@endif
                        <p class="product-price">@include('partials.product-price')</p>
                        <div class="cart-change">
                            @if($product->isPosted())<label for="many-{{ $key }}">How many<span class="sr-only"> {{ $product->name }}</span></label><input id="many-{{ $key }}" type="number" data-steps name="quantity[{{ $key }}]" min="0" max="{{ $product->most($line['option'], (new \App\Support\Cart(session()->driver()))->heldOrder()) }}" value="{{ $line['quantity'] }}" inputmode="numeric"><button>Update</button>@endif
                            <button name="remove" value="{{ $key }}">Remove<span class="sr-only"> {{ $product->name }}</span></button>
                        </div>
                    </div>
                </li>
            @endforeach
            </ul>
        </form>
        <p><a href="{{ route('shop') }}">Keep shopping</a></p>
    </section>
    @if($currencies === [])
        <section class="member-form"><p>These products have no price in the same currency, so they cannot be paid together. Take one out and buy it on its own.</p></section>
    @else
    <form class="member-form" method="post" action="{{ route('shop.checkout') }}" aria-labelledby="checkout-title">
        @csrf
        <h2 id="checkout-title">Checkout</h2>
        <p class="muted">No account needed. Fill in every box that is not marked optional.</p>
        @include('partials.currency-choice', ['name' => 'currency'])
        @if($posts)
            <label for="co-name">Full name</label><input id="co-name" name="name" required maxlength="120" autocomplete="name" value="{{ old('name', $usual['name'] ?? '') }}">
            <label for="co-country">Country</label><select id="co-country" name="country" required autocomplete="country"><option value="">Choose</option>@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(old('country', $usual['country'] ?? '') === $code)>{{ $country }}</option>@endforeach</select>
            <label for="co-street">Street address</label><input id="co-street" name="street" required maxlength="120" autocomplete="street-address" value="{{ old('street', $usual['street'] ?? '') }}">
            <label for="co-city">Town or city</label><input id="co-city" name="city" required maxlength="120" autocomplete="address-level2" value="{{ old('city', $usual['city'] ?? '') }}">
            <label for="co-region">State or region (optional)</label><input id="co-region" name="region" maxlength="120" autocomplete="address-level1" value="{{ old('region', $usual['region'] ?? '') }}">
            <label for="co-postcode">Postcode (optional)</label><input id="co-postcode" name="postcode" maxlength="120" autocomplete="postal-code" value="{{ old('postcode', $usual['postcode'] ?? '') }}">
            <label for="co-phone">Phone, so the courier can reach you</label><input id="co-phone" type="tel" name="phone" required maxlength="120" autocomplete="tel" value="{{ old('phone', $usual['phone'] ?? '') }}">
            @if($signedIn)<label class="check"><input type="checkbox" name="keep_address" value="1" @checked(old('keep_address'))> Keep this address in my account</label>@endif
        @endif
        <label for="co-email">Email address</label><input id="co-email" type="email" name="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}">
        <p class="muted">We send your receipt{{ $products->contains(fn ($p) => ! $p->isPosted()) ? ' and download link' : '' }} here. <a href="{{ route('privacy') }}#shop">Privacy</a></p>
        <dl class="order-lines" data-cart-sums>
            @foreach($currencies as $code)
                @php($sum = (int) $lines->sum(fn ($l) => $l['product']->priceIn($code) * $l['quantity']))
                @php($charge = $shop::chargeCurrency($code, $products))
                <div data-price-in="{{ $code }}"><dt>Products</dt><dd>{{ $sum === 0 ? 'Free' : ($charge === $code ? '' : 'About ').$money::label($sum, $code) }}</dd></div>
                @if($posts)@include('partials.delivery-prices', ['currencies' => [$code], 'with' => fn (string $in) => (int) $lines->sum(fn ($l) => $l['product']->priceIn($in) * $l['quantity'])])@endif
            @endforeach
        </dl>
        <div data-cart-sums>
        @foreach($currencies as $code)
            @php($charge = $shop::chargeCurrency($code, $products))
            @if($charge !== $code)<p class="muted" data-price-in="{{ $code }}">You are charged in {{ $shop::currencyName($charge) }}, {{ $money::label((int) $lines->sum(fn ($l) => $l['product']->priceIn($charge) * $l['quantity']), $charge) }} for the products. Your bank changes the amount at its own rate.</p>@endif
        @endforeach
        </div>
        @if($shop::terms())<details><summary>Delivery and returns</summary><p>{!! nl2br(e($shop::terms())) !!}</p></details>@endif
        <button type="submit" data-cart-pay>{{ $products->every(fn ($p) => $p->isFree()) && ! $posts ? 'Get it' : 'Continue to payment' }}</button>
        <p class="muted">You check everything once more before you pay.@if($shop::gateway()?->key() === 'paystack') You pay on Paystack’s secure page: your card number never reaches us.@endif</p>
    </form>
    @endif
</div>
@endif
@endsection
