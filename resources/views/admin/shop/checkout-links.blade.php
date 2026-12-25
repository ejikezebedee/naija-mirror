<nav class="filter shop-links" aria-label="Checkout">
@foreach(['admin.shop.checkout' => 'Checkout', 'admin.shop.discounts' => 'Discounts', 'admin.shop.delivery' => 'Delivery'] as $to => $name)<a href="{{ route($to) }}" @if(request()->routeIs($to, $to.'.*')) aria-current="page" class="pill" @endif>{{ $name }}</a> @endforeach
</nav>
