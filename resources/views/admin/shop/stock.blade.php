@extends('layouts.admin')
@section('title', 'Stock')
@section('content')
@php($size = fn ($r) => $r['product']->name.($r['option'] === '' ? '' : ', '.$r['option']))
@php($money = \App\Support\Money::class)
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Stock</h1><p>What you have, what is promised to buyers, and what is on its way.</p></div></div>
@include('admin.shop.stock-links')
<form method="get" action="{{ route('admin.shop.stock') }}" class="inline-form" role="search" aria-label="Stock"><label>Find by name, code or barcode<input name="find" maxlength="100" value="{{ $find }}" autocomplete="off"></label><button>Find</button></form>
@if($find !== '')<p><a href="{{ route('admin.shop.stock') }}">Show everything</a></p>@endif
@if($lots->isNotEmpty())
<div class="panel table-scroll"><h2>Delivery number {{ $find }}</h2>
    <table><thead><tr><th scope="col">When</th><th scope="col">What came</th><th scope="col">How many</th></tr></thead><tbody>
    @foreach($lots as $m)<tr><td>{{ $m->created_at->format('j M Y, H:i') }}</td><td><a href="{{ route('admin.shop.stock.product', $m->product_id) }}">{{ $m->product?->name }}{{ $m->option ? ', '.$m->option : '' }}</a></td><td>{{ $m->quantity }}{{ $m->reason === 'arrived_damaged' ? ' damaged' : '' }}</td></tr>@endforeach
    </tbody></table></div>
@endif
@if($suggestions !== [])
<section class="panel" aria-labelledby="order-more"><h2 id="order-more">Time to order more?</h2>
    <ul class="plain-list">
    @foreach($suggestions as $s)<li><a href="{{ route('admin.shop.stock.product', $s['product']) }}">{{ $size($s) }}</a>: {{ $s['left'] }} left{{ $s['incoming'] ? ', '.$s['incoming'].' on the way' : '' }}, {{ $s['sold'] }} sold in {{ \App\Services\Shop\StockBook::DAYS }} days. <strong>{{ $s['order'] }} more</strong> {{ $s['sold'] ? 'would last about '.$s['days'].' days' : 'would bring it above your number' }}.{{ $s['waiting'] ? ' '.$s['waiting'].' of them go to buyers who paid already.' : '' }}</li>@endforeach
    </ul>
    <p class="muted">Worked out from your own sales and the number you chose for each product. Nothing is ordered by itself.</p>
</section>
@endif
<div class="panel table-scroll">
    <table class="stock-table">
        <thead><tr><th scope="col">Size</th><th scope="col">Code</th><th scope="col">In stock</th><th scope="col">Promised</th><th scope="col">Free to sell</th><th scope="col">Want to hear</th><th scope="col">On its way</th><th scope="col">Damaged</th></tr></thead>
        @forelse(collect($rows)->groupBy(fn ($r) => $r['product']->id) as $sizes)
        <tbody>
            <tr><th scope="rowgroup" colspan="8" class="stock-name"><a href="{{ route('admin.shop.stock.product', $sizes[0]['product']) }}">{{ $sizes[0]['product']->name }}</a></th></tr>
            @foreach($sizes as $r)
            @php($low = $r['free'] !== null && $r['product']->low_at !== null && $r['free'] <= $r['product']->low_at)
            <tr><th scope="row">{{ $r['option'] === '' ? 'One size' : $r['option'] }}</th><td class="stock-code">{{ $r['variant']->sku ?? 'No code yet' }}</td>
                <td>{{ $r['left'] ?? 'No limit' }}</td><td>{{ $r['held'] + $r['owed'] ?: '' }}</td>
                <td>{{ $r['free'] ?? 'No limit' }}@if($low) <strong class="trend-down">Low</strong>@endif</td><td>{{ $wanted[$r['product']->id][$r['option']] ?? '' }}</td><td>{{ $r['incoming'] ?: '' }}</td><td>{{ $r['damaged'] ?: '' }}</td></tr>
            @endforeach
        </tbody>
        @empty
        <tbody><tr><td colspan="8">{{ $find !== '' ? 'Nothing found.' : 'No T-shirts yet. Files have no stock.' }}</td></tr></tbody>
        @endforelse
    </table>
    <p class="muted">In stock: without the pieces that are sold, also those you still have to send. Promised: kept for somebody who is paying now, or paid for and waiting for new pieces. Want to hear: people who asked for one email when it is back.{{ \App\Support\ShopSwitch::BackInStock->isOn() && ! \App\Services\Shop\BackInStock::privacyTells() ? ' Nobody can ask yet, because the privacy page does not tell of it.' : '' }}</p>
    <p><a href="{{ route('admin.shop.stock.csv') }}">Download this table</a> <a href="{{ route('admin.shop.stock.history') }}">Download the whole history</a></p>
</div>
@if($value !== null)
<div class="panel"><h2>What it cost</h2>
    <p>@if($value['sums'])<strong>{{ collect($value['sums'])->map(fn ($minor, $code) => $money::label($minor, $code))->join(' + ') }}</strong> for the pieces that are here, at the costs on your purchases, without delivery.@else No costs written down yet. They come from your purchases.@endif</p>
    @if($value['unknown'])<p class="muted">{{ $value['unknown'] }} {{ $value['unknown'] === 1 ? 'piece has' : 'pieces have' }} no cost written down, and {{ $value['unknown'] === 1 ? 'is' : 'are' }} not in this sum.</p>@endif
</div>
@endif
@if($find === '')
@can('shop.stock')
<div class="panel"><h2>Places</h2>
    <p>Everything is at your main place until you move it. Add a place if you keep pieces somewhere else too.</p>
    @foreach($places as $place)
    <details class="stock-place"><summary>{{ $place->name }}: {{ (int) $place->levels_sum_quantity }} {{ (int) $place->levels_sum_quantity === 1 ? 'piece' : 'pieces' }}</summary>
        <form method="post" action="{{ route('admin.shop.places.update', $place) }}">@csrf @method('PUT')<label>Name<input name="name" required maxlength="80" value="{{ $place->name }}"></label><label>Note (optional)<input name="note" maxlength="300" value="{{ $place->note }}"></label><button>Save</button></form>
        <form method="post" action="{{ route('admin.shop.places.destroy', $place) }}">@csrf @method('DELETE')<button>Remove this place</button></form></details>
    @endforeach
    <form method="post" action="{{ route('admin.shop.places.store') }}" class="inline-form">@csrf<label>New place<input name="name" required maxlength="80"></label><button>Add</button></form>
</div>
@endcan
@if($corrected->isNotEmpty())
<div class="panel table-scroll"><h2>Corrected by the site</h2>
    <p>Every night the site compares each number with its history. These did not agree in the last {{ \App\Services\Shop\StockBook::DAYS }} days. Count them.</p>
    <table><tbody>@foreach($corrected as $m)<tr><td>{{ $m->created_at->format('j M Y, H:i') }}</td><td><a href="{{ route('admin.shop.stock.product', $m->product_id) }}">{{ $m->product?->name }}{{ $m->option ? ', '.$m->option : '' }}</a></td><td>{{ $m->numbers() }}</td></tr>@endforeach</tbody></table>
</div>
@endif
@endif
@endsection
