@extends('layouts.admin')
@section('title', 'Shop')
@section('content')
@php($gateway = \App\Support\Shop::gateway())
@php($delivery = \App\Models\Setting::get('shop.delivery', []))
<div class="admin-heading"><div><div class="kicker">Commercial / Shop</div><h1>Shop</h1><p>Digital products, T-shirts and songs. The Shop link appears on the site with the first product you show.</p></div><div>@if(\App\Support\ShopSwitch::Today->isOn())<a class="pill" href="{{ route('admin.shop.today') }}">Today</a> @endif @if(auth()->user()->canAccess('shop.orders') && auth()->user()->canAccess('shop.money'))<a class="pill" href="{{ route('admin.shop.figures') }}">Figures</a> @endif @if(\App\Services\Shop\Finance\Documents::ready() && auth()->user()->canAccess('shop.papers'))<a class="pill" href="{{ route('admin.shop.papers') }}">Receipts and invoices</a> @endif @if(\App\Services\Shop\Finance\Ledger::ready() && auth()->user()->canAccess('shop.books'))<a class="pill" href="{{ route('admin.shop.books') }}">Books</a> @endif @if(\App\Services\Shop\Stock::hasBook() && Gate::any(['shop.stock', 'shop.purchases']))<a class="pill" href="{{ route('admin.shop.stock') }}">Stock</a> @endif @can('shop.orders')<a class="pill" href="{{ route('admin.shop.orders') }}">Orders</a>@if(\App\Services\Shop\Payments\Attempts::ready() && Gate::allows('shop.money')) <a class="pill" href="{{ route('admin.shop.payments') }}">Payments</a>@endif @endcan @if(\App\Support\Shop::keepsMore())@can('shop.settings')<a class="pill" href="{{ route('admin.shop.checkout') }}">Checkout</a> <a class="pill" href="{{ route('admin.shop.discounts') }}">Discounts</a>@endcan @endif @if(\App\Support\Tables::ready('product_reviews'))<a class="pill" href="{{ route(Gate::check('shop.marketing') ? 'admin.shop.reviews' : 'admin.shop.questions') }}">Marketing</a> @endif @if(\App\Services\Shop\Contents::isOpen())<a class="pill" href="{{ route('admin.shop.content') }}">Texts and pages</a> @endif @if(\App\Services\Shop\Channels\Channels::ready())@can('shop.settings')<a class="pill" href="{{ route('admin.shop.channels') }}">Other channels</a> @endcan @endif @if(\App\Services\Shop\Wholesale\Companies::ready())@can('shop.settings')<a class="pill" href="{{ route('admin.shop.wholesale') }}">Companies</a> @endcan @endif @if(\App\Services\Shop\Rules\Rules::ready())@can('shop.settings')<a class="pill" href="{{ route('admin.shop.rules') }}">Rules</a> @endcan @endif @if(\App\Models\ProductLabel::ready())<a class="pill" href="{{ route(Gate::check('shop.settings') ? 'admin.shop.countries' : 'admin.shop.sizes') }}">Rules and safety</a> @endif <a class="primary" href="{{ route('admin.shop.create') }}">Add a product</a></div></div>
@unless(\App\Support\Rooms::shopEnabled())<div class="notice">The shop is switched off in Publisher settings, so readers do not see it.</div>@endunless
@unless(\App\Support\ShopSwitch::Orders->isOn())<div class="notice">New orders are switched off below, so nobody can buy.</div>@endunless
@if(Gate::check('shop.settings') && ($early = app(\App\Services\Shop\Legal\CountryCheck::class)->early()) !== [])<div class="notice">People can order although something is missing for these countries: {{ implode(', ', $early) }}. <a href="{{ route('admin.shop.countries') }}">See what is missing</a></div>@endif
@if($gateway === null)<div class="notice">Paystack is not connected yet, so nobody can pay. Products say “Available soon”.</div>
@elseif($gateway->key() === 'practice')<div class="notice">Practice payments: no money moves. This works on a private copy only, never on the live site.</div>
@elseif(! app()->environment('production'))<div class="notice">Paystack test payments: no money moves.</div>@endif
<div class="panel table-scroll">
    <table>
        <thead><tr>@if($collections !== null)<th scope="col"><span class="sr">Choose</span></th>@endif<th scope="col">Product</th><th scope="col">Kind</th><th scope="col">Your prices</th><th scope="col">Left</th><th scope="col">On sale</th></tr></thead>
        <tbody>
        @forelse($products as $p)
            @php($missing = $p->missing())
            <tr>
                @if($collections !== null)<td><input type="checkbox" name="products[]" value="{{ $p->id }}" form="shop-together" aria-label="Choose {{ $p->name }}"></td>@endif
                <td><a href="{{ route('admin.shop.edit', $p) }}">{{ $p->name }}</a></td>
                <td>{{ $p->type->label() }}</td>
                <td>{{ $p->isFree() ? 'Free' : (collect($p->prices())->map(fn ($minor, $code) => \App\Support\Money::label($minor, $code))->join(', ') ?: ($p->priceLabel() ?? 'No price')) }}</td>
                <td>{{ $p->options ? collect($p->options)->map(fn ($left, $size) => $size.': '.($left ?? 'no limit'))->join(', ') : ($p->stock ?? 'No limit') }}</td>
                <td>@if($p->publish_at)Appears {{ $p->publish_at->format('j M Y, H:i') }} UTC{{ ($waits = $p->waitsFor()) === [] ? '' : ', once these pictures are there: '.implode(', ', $waits) }} @elseif(! $p->published)Hidden{{ ($waits = $p->waitsFor()) === [] ? '' : '. Waits for pictures: '.implode(', ', $waits) }} @elseif($p->buy_url)On {{ parse_url($p->buy_url, PHP_URL_HOST) }}@elseif($p->isSoldOut())Sold out @elseif($missing === [])Yes @else Not yet. Needs {{ implode(', ', $missing) }}@endif</td>
            </tr>
        @empty
            <tr><td colspan="6">No products yet. Add the first one to open the shop.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@if($collections !== null && $products->isNotEmpty())
<form id="shop-together" method="post" action="{{ route('admin.shop.products.together') }}">@csrf
    <p>With the ticked products: <button name="do" value="show">Show</button> <button name="do" value="hide">Hide</button> <button name="do" value="archive">Archive</button></p>
    <details @if($errors->hasAny(['tag', 'publish_at', 'collection_id'])) open @endif><summary>More for the ticked products</summary>
        <p class="inline-form"><label>Collection<select name="collection_id"><option value="">None</option>@foreach($collections as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></label> <button name="do" value="collection">Put them in it</button></p>
        <p class="inline-form"><label>Tag<input name="tag" maxlength="40" value="{{ old('tag') }}"></label> <button name="do" value="tag">Add the tag</button> <button name="do" value="untag">Take the tag away</button></p>
        <p class="inline-form"><label>Time (UTC)<input type="datetime-local" name="publish_at" value="{{ old('publish_at') }}"></label> <button name="do" value="appear">Let the hidden ones appear then</button></p>
        <p class="muted">Prices are never changed for many products at once here.</p>
    </details></form>
@endif
<p><a href="{{ route('admin.shop.products.csv') }}">Download all products for Excel (CSV)</a>@if(\App\Services\Shop\Catalogue::open()) · <a href="{{ route('admin.shop.gaps') }}">What is missing in your products</a>@endif</p>
@if($collections !== null)
<details class="panel" @if($errors->has('table')) open @endif><summary>Add or change many products from a table</summary>
    <p class="muted">Use the same columns as the download, saved as CSV. The code says which product a line is about. An empty cell changes nothing, and how many are left is never changed here. You see every change first, and nothing happens before you agree. New products start hidden. For their sizes, add a column “Sizes”, like “S, M, L”.</p>
    <form method="post" action="{{ route('admin.shop.products.import') }}" enctype="multipart/form-data">@csrf <input type="hidden" name="look" value="1">
        <label>Table<input type="file" name="table" accept=".csv,text/csv" required></label><button>Look at what it changes</button></form>
</details>
@endif
@php($top = \App\Services\Shop\ShopFront::chosen())
@if($products->isNotEmpty() || $top['banner'])
@php($places = \App\Http\Controllers\Admin\ShopFrontController::places())
@php($ticked = array_map('intval', old('banner') === null ? $top['featured'] : (array) old('featured', [])))
<form class="panel" method="post" action="{{ route('admin.shop.front') }}">@csrf @method('PUT')
    <h2>Front of the shop</h2>
    @if(\App\Services\Shop\Contents::isOpen())<p class="muted">More banners, texts, pictures and pages: <a href="{{ route('admin.shop.content') }}">Texts and pages of the shop</a></p>@endif
    <fieldset class="checks"><legend>Featured products, shown first</legend>
        @foreach($products as $p)<label class="check"><input type="checkbox" name="featured[]" value="{{ $p->id }}" @checked(in_array($p->id, $ticked, true))> {{ $p->name }}{{ $p->published ? '' : ' (hidden now)' }}</label>@endforeach
    </fieldset>
    <h3>Banner</h3>
    <p class="muted">A message at the top of the shop. Leave every box empty for no banner.</p>
    <label>Title<input name="banner[title]" maxlength="80" value="{{ old('banner.title', $top['banner']['title'] ?? '') }}"></label>
    <label>Text (optional)<input name="banner[text]" maxlength="200" value="{{ old('banner.text', $top['banner']['text'] ?? '') }}"></label>
    <label>Leads to<select name="banner[to]"><option value="">Nowhere</option>@foreach($places as $place => $name)<option value="{{ $place }}" @selected(old('banner.to', $top['banner']['to'] ?? '') === $place)>{{ $name }}</option>@endforeach</select></label>
    @if(isset($top['banner']['to']) && ! isset($places[$top['banner']['to']]))<p class="notice">The page this banner led to is gone. Choose another one.</p>@endif
    <label>From (UTC, optional)<input type="datetime-local" name="banner[from]" value="{{ old('banner.from', $top['banner']['from'] ?? '') }}"></label>
    <label>Until (UTC, optional)<input type="datetime-local" name="banner[until]" value="{{ old('banner.until', $top['banner']['until'] ?? '') }}"></label>
    <button class="primary">Save the front</button>
</form>
@endif
@if($collections !== null)
<section class="panel" aria-labelledby="shop-collections"><h2 id="shop-collections">Collections</h2>
    <p class="muted">A collection gets its own page in the shop when one of its products is on show.</p>
    @foreach($collections as $c)
    <details><summary>{{ $c->name }} ({{ $c->products_count }})</summary>
        <form method="post" action="{{ route('admin.shop.collections.update', $c) }}">@csrf @method('PUT')
            <label>Name<input name="name" required maxlength="120" value="{{ $c->name }}"></label><label>Slogan (optional)<input name="slogan" maxlength="200" value="{{ $c->slogan }}"></label><button>Save collection</button></form>
        <form method="post" action="{{ route('admin.shop.collections.destroy', $c) }}">@csrf @method('DELETE')<button>Delete collection</button></form>
    </details>
    @endforeach
    <form method="post" action="{{ route('admin.shop.collections.store') }}">@csrf
        <label>New collection<input name="name" required maxlength="120"></label><label>Slogan (optional)<input name="slogan" maxlength="200"></label><button>Add collection</button></form>
</section>
@endif
@if($archived->isNotEmpty())
<section class="panel" aria-labelledby="shop-archived"><h2 id="shop-archived">Archived</h2>
    <ul class="plain-list">@foreach($archived as $p)<li><a href="{{ route('admin.shop.edit', $p) }}">{{ $p->name }}</a></li>@endforeach</ul>
</section>
@endif
@can('shop.settings')
<form class="panel" method="post" action="{{ route('admin.shop.settings') }}">
    @csrf @method('PUT')
    <h2>Delivery and messages</h2>
    <p class="muted">What a buyer pays for one parcel, however much is in it. 0 = free. Leave every box of a line empty to not deliver there. Buyers in other countries see and pay dollars or euros, so fill those in; naira is used there only while dollars cannot be charged.</p>
    @foreach([\App\Support\Shop::HOME => 'In Nigeria', \App\Support\Shop::ABROAD => 'Other countries'] as $zone => $label)
    <fieldset class="price-boxes"><legend>{{ $label }}</legend>
        @foreach(array_intersect_key(\App\Support\Money::WORLD, array_flip($gateway?->currencies() ?? ['USD', 'NGN'])) as $code => $name)<label>{{ $name }} ({{ \App\Support\Money::CURRENCIES[$code] }})<input type="text" inputmode="decimal" name="delivery[{{ $zone }}][{{ $code }}]" maxlength="20" autocomplete="off" value="{{ old("delivery.$zone.$code", isset($delivery[$zone][$code]) ? number_format($delivery[$zone][$code] / 100, 2, '.', '') : '') }}"></label>@endforeach
    </fieldset>
    @endforeach
    <label>Email me about new orders at<input type="email" name="notify" maxlength="255" value="{{ old('notify', \App\Models\Setting::get('shop.notify_email')) }}"></label>
    <label>Delivery times and returns, in your own words (buyers see it before they pay)<textarea name="terms" rows="4" maxlength="3000">{{ old('terms', \App\Support\Shop::terms()) }}</textarea></label>
    @can('membership.manage')
    <input type="hidden" name="charge_usd" value="0">
    <label class="check"><input type="checkbox" name="charge_usd" value="1" @checked(old('charge_usd', \App\Support\Members::chargesDollars()))> My Paystack account can take US dollars (also used for membership)</label>
    @endcan
    <p class="muted">Paystack has no euro. Buyers who choose euros pay your dollar price, and the page tells them. Without dollars at Paystack, everyone pays your naira price.</p>
    <button class="primary">Save</button>
</form>
<form class="panel" method="post" action="{{ route('admin.shop.switches') }}">
    @csrf @method('PUT')
    <h2>Switches</h2>
    @foreach(\App\Support\ShopSwitch::cases() as $switch)
    <input type="hidden" name="switches[{{ $switch->value }}]" value="0">
    <label class="check"><input type="checkbox" name="switches[{{ $switch->value }}]" value="1" @checked($switch->isOn())> {{ $switch->label() }}</label>
    <p class="muted">{{ $switch->help() }}</p>
    @endforeach
    <button class="primary">Save switches</button>
</form>
@endcan
@endsection
