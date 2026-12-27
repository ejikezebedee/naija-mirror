{{-- The cart that slides in (shop.js). Everything else about an order is on the cart page. --}}
<div class="drawer-page" data-count="{{ (int) $lines->sum('quantity') }}" data-minutes="{{ \App\Http\Middleware\KeepCart::minutes(request()) }}">
    <h2 tabindex="-1">Your cart</h2>
    @if(session('added'))<p role="status" class="drawer-added">{{ session('added') }} is in your cart.</p>@endif
    @if($changed)<p role="status" class="notice">Something in your cart can no longer be bought, or fewer are left. <a href="{{ route('shop.cart') }}">Look at your cart</a></p>@endif
    @if($lines->isEmpty())
        <p>Your cart is empty.</p>
    @else
        <ul class="cart-lines">
        @foreach($lines as $key => $line)
            @php($product = $line['product'])
            <li>
                <a class="product-picture" href="{{ $product->url() }}" tabindex="-1" aria-hidden="true">@if($line['artwork'])<img class="own-picture" src="{{ route('studio.approved', [$line['artwork']->uuid, $line['artwork']->sides()[0]]) }}" width="72" height="72" alt="">@elseif($product->media?->isPublic())<img src="{{ $product->media->url(480) }}" width="72" height="72" alt="">@else<span class="product-blank"></span>@endif</a>
                <div>
                    <h3><a href="{{ $product->url() }}" translate="no">{{ $product->name }}</a></h3>
                    @if($line['artwork'])<p class="muted">Your own design</p>@endif
                    @if($line['option'])<p>Size {{ $line['option'] }}</p>@endif
                    <p class="product-price">@if($line['quantity'] > 1)<span>{{ $line['quantity'] }} ×</span>@endif @include('partials.product-price')</p>
                    <form method="post" action="{{ route('shop.cart.update') }}" data-take-out>@csrf @method('PUT')<button name="remove" value="{{ $key }}">Remove<span class="sr-only" translate="no"> {{ $product->name }}</span></button></form>
                </div>
            </li>
        @endforeach
        </ul>
        @if($sums !== [])<p class="drawer-sum"><span>Together</span> <strong class="product-price">@foreach($sums as $code => $minor)<span data-price-in="{{ $code }}">{{ $minor === 0 ? 'Free' : (\App\Support\Shop::chargeCurrency($code, $lines->pluck('product')) === $code ? '' : 'About ').\App\Support\Money::label($minor, $code) }}</span> @endforeach</strong></p>
        <p class="muted">Delivery and discounts are worked out in the next step.</p>@endif
        <p><a class="buy-button" href="{{ route('shop.cart') }}">Go to checkout</a></p>
    @endif
</div>
