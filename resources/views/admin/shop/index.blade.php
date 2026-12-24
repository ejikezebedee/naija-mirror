@extends('layouts.admin')
@section('title', 'Shop')
@section('content')
@php($gateway = \App\Support\Shop::gateway())
@php($delivery = \App\Models\Setting::get('shop.delivery', []))
<div class="admin-heading"><div><div class="kicker">Commercial / Shop</div><h1>Shop</h1><p>Digital products, T-shirts and songs. The Shop link appears on the site with the first product you show.</p></div><div>@if(auth()->user()->canAccess('shop.orders') && auth()->user()->canAccess('shop.money'))<a class="pill" href="{{ route('admin.shop.figures') }}">Figures</a> @endif @can('shop.orders')<a class="pill" href="{{ route('admin.shop.orders') }}">Orders</a>@endcan <a class="primary" href="{{ route('admin.shop.create') }}">Add a product</a></div></div>
@unless(\App\Support\Rooms::shopEnabled())<div class="notice">The shop is switched off in Publisher settings, so readers do not see it.</div>@endunless
@unless(\App\Support\ShopSwitch::Orders->isOn())<div class="notice">New orders are switched off below, so nobody can buy.</div>@endunless
@if($gateway === null)<div class="notice">Paystack is not connected yet, so nobody can pay. Products say “Available soon”.</div>
@elseif($gateway->key() === 'practice')<div class="notice">Practice payments: no money moves. This works on a private copy only, never on the live site.</div>
@elseif(! app()->environment('production'))<div class="notice">Paystack test payments: no money moves.</div>@endif
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Product</th><th scope="col">Kind</th><th scope="col">Your prices</th><th scope="col">Left</th><th scope="col">On sale</th></tr></thead>
        <tbody>
        @forelse($products as $p)
            @php($missing = $p->missing())
            <tr>
                <td><a href="{{ route('admin.shop.edit', $p) }}">{{ $p->name }}</a></td>
                <td>{{ $p->type->label() }}</td>
                <td>{{ $p->isFree() ? 'Free' : (collect($p->prices())->map(fn ($minor, $code) => \App\Support\Money::label($minor, $code))->join(', ') ?: ($p->priceLabel() ?? 'No price')) }}</td>
                <td>{{ $p->options ? collect($p->options)->map(fn ($left, $size) => $size.': '.($left ?? 'no limit'))->join(', ') : ($p->stock ?? 'No limit') }}</td>
                <td>@if(! $p->published)Hidden @elseif($p->buy_url)On {{ parse_url($p->buy_url, PHP_URL_HOST) }}@elseif($p->isSoldOut())Sold out @elseif($missing === [])Yes @else Not yet. Needs {{ implode(', ', $missing) }}@endif</td>
            </tr>
        @empty
            <tr><td colspan="5">No products yet. Add the first one to open the shop.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@can('shop.settings')
<form class="panel" method="post" action="{{ route('admin.shop.settings') }}">
    @csrf @method('PUT')
    <h2>Delivery and messages</h2>
    <p class="muted">What a buyer pays for one parcel, however much is in it. 0 = free. Leave every box of a line empty to not deliver there.</p>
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
