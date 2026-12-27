@extends('layouts.public')
@section('title', 'Your cart | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
@php($quick = \App\Support\ShopSwitch::Quick->isOn())
@include('partials.shop-head')
@php($money = \App\Support\Money::class)
@php($shop = \App\Support\Shop::class)
@php($states = false)
<header class="room-title" data-cart-count="{{ (int) $lines->sum('quantity') }}" data-cart-minutes="{{ \App\Http\Middleware\KeepCart::minutes(request()) }}"><h1>Your cart</h1></header>
@if(session('added'))<p role="status" class="notice cart-added">{{ session('added') }} is in your cart. <a href="{{ route('shop') }}">Keep shopping</a></p>@endif
@if(session('kept'))<p role="status" class="notice">{{ session('kept') }}</p>@endif
@if(session('missing'))<p role="status" class="notice">{{ session('missing') }}</p>@endif
@if($changed)<p role="status" class="notice" data-changed>Your cart has changed since you filled it: something is no longer for sale, or fewer are left. What is only sold out for now is under “Saved for later”. Check it before you pay.</p>@endif
@if($unpaid)<p class="notice">You have not paid for order {{ $unpaid->number() }} yet. It keeps {{ $unpaid->points_used > 0 ? 'your points' : 'the discount '.$unpaid->discount_name }}. <a href="{{ route('shop.order', $unpaid->uuid) }}">Open that order</a></p>@endif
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
                        <h2><a href="{{ $product->url() }}" translate="no">{{ $product->name }}</a></h2>
                        @if($line['artwork'])<p>Your own design: {{ mb_strtolower(collect($line['artwork']->sides())->map(fn ($s) => \App\Services\Studio\DesignContent::SIDES[$s] ?? $s)->join(', ', ' and ')) }}</p>@endif
                        @if($line['option'])<p class="cart-size"><label>Size <select name="option[{{ $key }}]" aria-label="Size of {{ $product->name }}">@foreach(array_keys($product->options) as $size)@php($size = (string) $size)<option value="{{ $size }}" @selected($size === $line['option']) @disabled($size !== $line['option'] && $product->leftOf($size) === 0 && ! $product->comesLater($size))>{{ $size }}</option>@endforeach</select></label></p>@endif
                        @if($line['artwork']?->design_id && $product->hasStudio())<p><a href="{{ route('shop.design', [$product->slug, 'design' => $line['artwork']->design_id]) }}">Change the design</a> <span class="muted">Approve it again to put the new one in the cart, then remove this one.</span></p>@endif
                        @if($line['later'])<p class="notice product-later"><strong>{{ \App\Models\Product::LATER[$product->later()['kind']] }}{{ $line['later'] < $line['quantity'] ? ' ('.$line['later'].' of '.$line['quantity'].')' : '' }}.</strong> {{ $product->later()['note'] }} You pay now.</p>@endif
                        <p class="product-price">@include('partials.product-price')</p>
                        @if($product->isPosted() && $product->said()?->countries)<p class="muted">@include('partials.product-countries', ['where' => $product->said()->countries])</p>@endif
                        <div class="cart-change">
                            @if($product->isPosted())<label for="many-{{ $key }}">How many<span class="sr-only" translate="no"> {{ $product->name }}</span></label><input id="many-{{ $key }}" type="number" data-steps name="quantity[{{ $key }}]" min="0" max="{{ $most[$key] }}" value="{{ $line['quantity'] }}" inputmode="numeric"><button>Update</button>@endif
                            @unless($line['artwork'])<button name="later" value="{{ $key }}">Save for later<span class="sr-only" translate="no">: {{ $product->name }}</span></button>@endunless
                            <button name="remove" value="{{ $key }}">Remove<span class="sr-only" translate="no"> {{ $product->name }}</span></button>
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
        @csrf <input type="hidden" name="choices" value="1"><input type="hidden" name="language" value="" data-language>
        {{-- Enter in a box presses the first button of a form: this one, not "Use this code". --}}
        <button class="sr-only" tabindex="-1" aria-hidden="true">Continue</button>
        <h2 id="checkout-title">Checkout</h2>
        <p class="muted">No account needed. Fill in every box that is not marked optional.</p>
        @include('partials.currency-choice', ['name' => 'currency'])
        @if($spots !== [])
        <fieldset class="collect-choice"><legend>How do you want to get it?</legend>
            @if($countries !== [])<button form="collect-form" name="collect" value="home" aria-pressed="{{ $collect === null ? 'true' : 'false' }}">Send it to my address</button>@endif
            @foreach($spots as $id => $point)<button form="collect-form" name="collect" value="{{ $id }}" aria-pressed="{{ $collect === $id ? 'true' : 'false' }}">Collect it: {{ $point['name'] }}</button>@endforeach
        </fieldset>
        @endif
        @if($collect !== null)
            <input type="hidden" name="collect" value="{{ $collect }}">
            <p class="preserve">{{ $spots[$collect]['address'] }}</p>
            @if($spots[$collect]['hours'])<p>{{ $spots[$collect]['hours'] }}</p>@endif
            <label for="co-name">Full name</label><input id="co-name" name="name" required maxlength="120" autocomplete="name" value="{{ old('name', $usual['name'] ?? '') }}">
            <label for="co-phone">Phone</label><input id="co-phone" type="tel" name="phone" required maxlength="120" autocomplete="tel" value="{{ old('phone', $usual['phone'] ?? '') }}">
        @elseif($posts)
            @php($in = (string) old('country', $place['country'] ?: ($usual['country'] ?? '')))
            @php($form = \App\Support\AddressFormat::form())
            <label for="co-name">Full name</label><input id="co-name" name="name" required maxlength="120" autocomplete="name" value="{{ old('name', $usual['name'] ?? '') }}">
            <label for="co-country">Country</label><select id="co-country" name="country" required autocomplete="country" data-address="{{ json_encode($form) }}" @if($own) data-choice @endif><option value="">Choose</option>@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(old('country', $place['country'] ?: ($usual['country'] ?? '')) === $code)>{{ $country }}</option>@endforeach</select>
            <label for="co-street">Street address</label><input id="co-street" name="street" required maxlength="120" autocomplete="street-address" value="{{ old('street', $usual['street'] ?? '') }}">
            <label for="co-city">Town or city</label><input id="co-city" name="city" required maxlength="120" autocomplete="address-level2" value="{{ old('city', $usual['city'] ?? '') }}">
            @php($states = $own && \App\Services\Shop\Shipping\Zones::hasStates())
            <label for="co-region">{{ $states ? 'State or region (in Nigeria, the delivery price depends on it)' : 'State or region' }} @unless($states)<span data-optional @if(in_array($in, $form['region'], true)) hidden @endif>(optional)</span>@endunless</label><input id="co-region" name="region" maxlength="120" autocomplete="address-level1" @required(in_array($in, $form['region'], true)) @if($own) data-choice @endif @if($states) list="co-states" @endif value="{{ old('region', $place['region'] ?: ($usual['region'] ?? '')) }}">
            @if($states)<datalist id="co-states">@foreach(\App\Services\Shop\Shipping\States::ALL as $state)<option value="{{ $state }}">@endforeach</datalist>@endif
            <label for="co-postcode">Postcode <span data-optional @if(in_array($in, $form['postcode'], true)) hidden @endif>(optional)</span></label><input id="co-postcode" name="postcode" maxlength="120" autocomplete="postal-code" placeholder="{{ $form['examples'][$in] ?? '' }}" @required(in_array($in, $form['postcode'], true)) value="{{ old('postcode', $usual['postcode'] ?? '') }}">
            <label for="co-phone">Phone, so the courier can reach you</label><input id="co-phone" type="tel" name="phone" required maxlength="120" autocomplete="tel" value="{{ old('phone', $usual['phone'] ?? '') }}">
            @if($signedIn)<label class="check"><input type="checkbox" name="keep_address" value="1" @checked(old('keep_address'))> Keep this address in my account</label>@endif
        @elseif($countries !== [])
            <label for="co-country">Country</label><select id="co-country" name="country" required autocomplete="country"><option value="">Choose</option>@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(old('country') === $code)>{{ $country }}</option>@endforeach</select>
        @endif
        <label for="co-email">Email address</label><input id="co-email" type="email" name="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}">
        <p class="muted">We send your receipt{{ $products->contains(fn ($p) => ! $p->isPosted()) ? ' and download link' : '' }} here. <a href="{{ route('privacy') }}#shop">Privacy</a></p>
        <div data-cart-sums>
        @foreach($methods as $zone => $ways)@if($zone !== $collect && count($ways) > ($shop::isUsual($zone) ? 0 : 1))
        <fieldset class="plan-choice" data-zone="{{ $zone }}"><legend>{{ $shop::placeLabel($zone) }}</legend>
            @php($picked = isset($ways[$choices['method'][$zone] ?? '']) ? $choices['method'][$zone] : ($shop::isUsual($zone) ? 'standard' : (string) array_key_first($ways)))
            @if($shop::isUsual($zone))<label><input type="radio" name="method[{{ $zone }}]" value="standard" data-choice @checked($picked === 'standard')> <span>Usual delivery @if($shop::standardDays($zone))<span class="muted">{{ $shop::standardDays($zone) }}</span>@endif</span></label>@endif
            @foreach($ways as $id => $way)<label><input type="radio" name="method[{{ $zone }}]" value="{{ $id }}" data-choice @checked($picked === (string) $id)> <span>{{ $way['name'] }} @foreach($currencies as $code)@php($in = $shop::chargeCurrency($code, $products, $zone, $grams))@if($in)<span data-price-in="{{ $code }}">{{ $money::label($way['prices'][$in], $in) }}</span>@endif @endforeach @if($way['days'])<span class="muted">{{ $way['days'] }}</span>@endif</span></label>@endforeach
        </fieldset>
        @endif @endforeach
        @if($nowhere)<p class="notice">@if($shop::delivers($shop::zone($place['country'], $place['region'])))We have no delivery price for this parcel to that place. <a href="{{ route('contact') }}">Contact us</a>.@else We do not deliver there.@endif</p>
        @elseif($own && $place['country'] === '')<p class="muted">Some places have their own delivery price. Choose your country to see yours.</p>
        @elseif($states && $place['country'] === 'NG' && \App\Services\Shop\Shipping\States::code($place['region']) === null)<p class="muted">Write your state to see its delivery price.</p>@endif
        </div>
        @if($wraps)
        <label class="check"><input type="checkbox" name="wrap" value="1" data-choice @checked($choices['wrap'] ?? false)> Wrap it as a gift @foreach($currencies as $code)@php($in = $shop::chargeCurrency($code, $products))<span data-price-in="{{ $code }}">({{ $shop::wrapPrice($in) === 0 ? 'free' : $money::label((int) $shop::wrapPrice($in), $in) }})</span> @endforeach</label>
        <label for="co-gift">Message on the gift card (optional)</label><textarea id="co-gift" name="gift_message" rows="3" maxlength="300">{{ old('gift_message') }}</textarea>
        @endif
        @if($points > 0)<label class="check"><input type="checkbox" name="points" value="1" data-choice @checked($choices['points'] ?? false)> <span>Pay with my points. You have {{ number_format($points) }}. <span class="muted">{{ \App\Services\Shop\Loyalty::worthText() }}. They pay for products, not for delivery.</span></span></label>@endif
        @if($codes)
        <label for="co-code">Discount code (optional)</label><div class="code-box"><input id="co-code" name="code" maxlength="50" autocomplete="off" autocapitalize="characters" spellcheck="false" data-choice value="{{ old('code', $choices['code'] ?? '') }}"><button name="_method" value="PUT" formaction="{{ route('shop.cart.update') }}" formnovalidate data-choose>Use this code</button></div>
        @elseif($wraps || $own || $points > 0 || array_filter($methods))<button name="_method" value="PUT" formaction="{{ route('shop.cart.update') }}" formnovalidate data-choose>Show the new total</button>
        @endif
        <p class="cart-said" role="status" data-choices-said></p>
        @if($shop::keepsMore())@include('partials.billing-fields')@endif
        <dl class="order-lines" data-cart-sums>
            @foreach($currencies as $code)
                @php($sum = (int) $lines->sum(fn ($l) => $l['product']->priceIn($code) * $l['quantity']))
                @php($charge = $shop::chargeCurrency($code, $products))
                <div data-price-in="{{ $code }}"><dt>Products</dt><dd>{{ $sum === 0 ? 'Free' : ($charge === $code ? '' : 'About ').$money::label($sum, $code) }}</dd></div>
                @include('partials.cart-sums', ['zones' => $quotes[$code], 'about' => $abroad[$code] ?? null])
            @endforeach
        </dl>
        <div data-cart-sums>
        @foreach($currencies as $code)
            @php($charge = $shop::chargeCurrency($code, $products))
            @if($charge !== $code)<p class="muted" data-price-in="{{ $code }}">You are charged in {{ $shop::currencyName($charge) }}, {{ $money::label((int) $lines->sum(fn ($l) => $l['product']->priceIn($charge) * $l['quantity']), $charge) }} for the products. Your bank changes the amount at its own rate.</p>@endif
        @endforeach
        </div>
        @if($shop::taxes() !== [])<p class="muted">Where tax applies, it is in the price. You see how much before you pay.</p>@endif
        <label class="check"><input type="checkbox" name="news" value="1" @checked(old('news'))> Email me The Mirror briefing, our newsletter. It is not needed for your order. You confirm it in a separate email.</label>
        @if($shop::terms())<details><summary>Delivery and returns</summary><p>{!! nl2br(e($shop::terms())) !!}</p></details>@endif
        @if(\App\Support\DownloadWish::asks($products))@include('partials.download-wish')@endif
        <button type="submit" data-cart-pay>{{ $free ? 'Get it' : 'Continue to payment' }}</button>
        @if($signedIn && \App\Models\BasketReminder::open() && \App\Models\BasketReminder::of(session('reader_hash')) === null)<p class="muted">Not ready yet? <a href="{{ route('reader') }}#cart-reminder">Let us remind you of your cart by email</a>.</p>@endif
        <p class="muted">You check everything once more before you pay.@if($shop::gateway()?->key() === 'paystack') You pay on Paystack’s secure page: your card number never reaches us.@endif</p>
    </form>
    @if($spots !== [])<form id="collect-form" method="post" action="{{ route('shop.cart.update') }}" hidden>@csrf @method('PUT')</form>@endif
    @endif
</div>
@endif
@if($saved->isNotEmpty())
<section class="saved-later price-choice" aria-labelledby="saved-title">
    <h2 id="saved-title">Saved for later</h2>
    @unless($signedIn)<p class="muted">Kept in this browser for two hours. <a href="{{ route('reader') }}">Sign in</a> to keep it on every device.</p>@endunless
    <ul class="cart-lines">
    @foreach($saved as $key => $line)
        @php([$product, $state] = [$line['product'], $line['product']->state()])
        @php($left = $state === \App\Models\Product::ON_SITE && $product->hasOption($line['option']) ? $product->leftOf($line['option']) !== 0 || $product->comesLater($line['option']) : null)
        <li><a class="product-picture" href="{{ $product->url() }}" tabindex="-1" aria-hidden="true">@if($product->media?->isPublic())<img src="{{ $product->media->url(480) }}" width="110" height="110" alt="" loading="lazy">@else<span class="product-blank"></span>@endif</a>
            <div><h3><a href="{{ $product->url() }}" translate="no">{{ $product->name }}</a></h3>
                @if($line['option'])<p>Size {{ $line['option'] }}</p>@endif
                <p class="product-price">@include('partials.product-price')</p>
                @if($state === \App\Models\Product::SOLD_OUT || $left === false)<p>Sold out</p>@elseif($state === \App\Models\Product::SOON)<p>Available soon</p>@endif
                <form class="cart-change" method="post" action="{{ route('shop.cart.saved') }}">@csrf <input type="hidden" name="key" value="{{ $key }}">
                    @if($left)<button name="do" value="move">Put in the cart<span class="sr-only" translate="no">: {{ $product->name }}</span></button>@elseif($state === \App\Models\Product::ON_SITE && $left === null)<a href="{{ $product->url() }}">Choose a size</a>@endif
                    <button name="do" value="remove">Remove<span class="sr-only" translate="no">: {{ $product->name }}</span></button></form></div></li>
    @endforeach
    </ul>
</section>
@endif
@include('partials.shop-looked', ['currencies' => $currencies, 'looked' => (new \App\Support\LookedAt(session()->driver()))->products($lines->pluck('product.id')->all())])
@endsection
