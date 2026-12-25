<nav class="filter shop-links" aria-label="Stock">
@foreach(['admin.shop.stock' => ['Stock', Gate::any(['shop.stock', 'shop.purchases'])], 'admin.shop.counts' => ['Count', auth()->user()->canAccess('shop.stock')], 'admin.shop.purchases' => ['Purchases', Gate::any(['shop.stock', 'shop.purchases'])], 'admin.shop.suppliers' => ['Suppliers', auth()->user()->canAccess('shop.purchases')]] as $to => [$name, $may])
@if($may)<a href="{{ route($to) }}" @if(request()->routeIs($to, $to.'.*')) aria-current="page" class="pill" @endif>{{ $name }}</a> @endif
@endforeach
@if(\App\Services\Shop\Suppliers\Supply::isOn())
@if(Gate::any(['shop.purchases', 'shop.supply_approve']))<a href="{{ route('admin.shop.supplier-orders') }}" @if(request()->routeIs('admin.shop.supplier-orders*')) aria-current="page" class="pill" @endif>Supplier orders</a> @endif
@can('shop.production')<a href="{{ route('admin.shop.production') }}" @if(request()->routeIs('admin.shop.production*', 'admin.shop.making')) aria-current="page" class="pill" @endif>Production</a>@endcan
@endif
</nav>
