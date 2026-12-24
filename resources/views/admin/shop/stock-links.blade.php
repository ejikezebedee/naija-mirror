<nav class="filter shop-links" aria-label="Stock">
@foreach(['admin.shop.stock' => ['Stock', true], 'admin.shop.counts' => ['Count', auth()->user()->canAccess('shop.stock')], 'admin.shop.purchases' => ['Purchases', true], 'admin.shop.suppliers' => ['Suppliers', auth()->user()->canAccess('shop.purchases')]] as $to => [$name, $may])
@if($may)<a href="{{ route($to) }}" @if(request()->routeIs($to, $to.'.*')) aria-current="page" class="pill" @endif>{{ $name }}</a> @endif
@endforeach
</nav>
