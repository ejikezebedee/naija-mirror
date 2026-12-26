<nav class="filter shop-links" aria-label="Books">
@foreach(['admin.shop.books' => 'Overview', 'admin.shop.books.missing' => 'What is missing', 'admin.shop.books.costs' => 'Type a cost', 'admin.shop.books.profit' => 'Profit', 'admin.shop.books.compare' => 'Compare', 'admin.shop.books.entries' => 'All entries'] as $to => $name)<a href="{{ route($to) }}" @if(request()->routeIs($to)) aria-current="page" class="pill" @endif>{{ $name }}</a> @endforeach
</nav>
@unless(\App\Services\Shop\Finance\Books::isOn())<div class="notice">The books are switched off on the Shop page. Nothing new is written, and nothing is lost.</div>@endunless
