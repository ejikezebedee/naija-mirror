@extends('layouts.admin')
@section('title', 'Shop')
@section('content')
<div class="admin-heading"><div><div class="kicker">Commercial / Shop</div><h1>Shop</h1><p>Digital products, T-shirts and songs. The Shop link appears on the site with the first product you show.</p></div><a class="primary" href="{{ route('admin.shop.create') }}">Add a product</a></div>
@unless(\App\Support\Rooms::shopEnabled())<div class="notice">The shop is switched off in Publisher settings, so readers do not see it.</div>@endunless
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Product</th><th scope="col">Kind</th><th scope="col">Price</th><th scope="col">Checkout link</th><th scope="col">In the shop</th></tr></thead>
        <tbody>
        @forelse($products as $p)
            <tr>
                <td><a href="{{ route('admin.shop.edit', $p) }}">{{ $p->name }}</a></td>
                <td>{{ $p->type->label() }}</td>
                <td>{{ $p->priceLabel() ?? 'No price' }}</td>
                <td>{{ $p->buy_url ? parse_url($p->buy_url, PHP_URL_HOST) : 'None: shows “Available soon”' }}</td>
                <td>{{ $p->published ? 'Yes' : 'Hidden' }}</td>
            </tr>
        @empty
            <tr><td colspan="5">No products yet. Add the first one to open the shop.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
