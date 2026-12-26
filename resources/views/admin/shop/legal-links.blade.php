<nav class="filter shop-links" aria-label="Rules and safety">
@foreach(['admin.shop.countries' => ['Countries', 'shop.settings'], 'admin.shop.sizes' => ['Size tables', 'shop.manage'], 'admin.shop.makers' => ['Makers', 'shop.manage'], 'admin.shop.recalls' => ['Recalls', 'shop.recalls']] as $to => [$name, $right])@can($right)<a href="{{ route($to) }}" @if(request()->routeIs($to, $to.'.*')) aria-current="page" class="pill" @endif>{{ $name }}</a> @endcan @endforeach
</nav>
