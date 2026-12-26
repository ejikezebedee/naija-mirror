@extends('layouts.admin')
@section('title', 'Shop figures')
@section('content')
<div class="print-page">
@php($R = \App\Services\Analytics\Report::class)
@php($label = fn (int $minor, string $code) => ($minor < 0 ? '−' : '').\App\Support\Money::label(abs($minor), $code))
@php($all = fn (array $sums) => $sums === [] ? '0' : collect($sums)->map(fn (int $minor, string $code) => $label($minor, $code))->join(' + '))
@php($trend = fn (int $a, int $b) => ($c = $R::change($a, $b)) ? ($b === 0 ? 'None in the time before' : $c['text'].' against the time before') : 'Nothing in the time before either')
<div class="admin-heading">
    <div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Shop figures</h1>
        <p>{{ $from->format('j F Y') }}{{ $length > 1 ? ' to '.$to->format('j F Y') : '' }}, compared with the {{ $length === 1 ? 'day' : $length.' days' }} before. Counted from your orders.</p></div>
    <nav class="filter no-print" aria-label="Which days">@foreach(\App\Http\Controllers\Admin\ShopFiguresController::PERIODS as $key => $name)<a href="{{ route('admin.shop.figures', ['period' => $key]) }}" @if($period === (string) $key) aria-current="page" class="pill" @endif>{{ $name }}</a> @endforeach</nav>
</div>
<section class="panel" aria-labelledby="fig-todo">
    <h2 id="fig-todo">To do now</h2>
    <ul class="plain-list">
        <li><a href="{{ route('admin.shop.orders', ['show' => 'to-send']) }}">{{ $todo['toSend'] }} {{ $todo['toSend'] === 1 ? 'parcel' : 'parcels' }} to send</a>@if($todo['late'])<strong class="trend-down">, {{ $todo['late'] }} waiting longer than {{ \App\Services\Shop\ShopFigures::LATE_DAYS }} days</strong>@endif</li>
        @if($todo['oversold'])<li class="trend-down">{{ $todo['oversold'] }} sold with not enough left: get another piece, or refund</li>@endif
        @if($todo['unfinished'])<li>{{ $todo['unfinished'] }} {{ $todo['unfinished'] === 1 ? 'order was' : 'orders were' }} started in the last month and never paid</li>@endif
        @foreach($todo['low'] as $low)<li>@can('shop.manage')<a href="{{ route('admin.shop.edit', $low['id']) }}">{{ $low['text'] }}</a>@else{{ $low['text'] }}@endcan</li>@endforeach
    </ul>
</section>
<section class="panel" aria-labelledby="fig-sales">
    <h2 id="fig-sales">Sales</h2>
    <div class="metrics">
        <div class="metric"><span class="kicker">Sales</span><strong>{{ $all($now['sales']) }}</strong><small>Before: {{ $all($before['sales']) }}</small></div>
        <div class="metric"><span class="kicker">Refunds</span><strong>{{ $all($now['refunds']) }}</strong><small>Before: {{ $all($before['refunds']) }}</small></div>
        <div class="metric"><span class="kicker">Sales minus refunds</span><strong>{{ $all($now['net']) }}</strong><small>Before: {{ $all($before['net']) }}</small></div>
        <div class="metric"><span class="kicker">Average order</span><strong>{{ $all($now['average']) }}</strong><small>Before: {{ $all($before['average']) }}</small></div>
        <div class="metric"><span class="kicker">Orders</span><strong>{{ number_format($now['orders']) }}</strong><small>{{ $trend($now['orders'], $before['orders']) }}</small></div>
        <div class="metric"><span class="kicker">New buyers</span><strong>{{ number_format($now['newBuyers']) }}</strong><small>{{ $now['returningBuyers'] }} came back</small></div>
        <div class="metric"><span class="kicker">Sales per buyer</span><strong>{{ $all($perBuyer) }}</strong><small>Since the shop opened, after refunds are taken off</small></div>
    </div>
    @if($now['payFailed'])<p class="trend-down">{{ $now['payFailed'] }} {{ $now['payFailed'] === 1 ? 'order' : 'orders' }} could not open the payment page and {{ $now['payFailed'] === 1 ? 'was' : 'were' }} not paid.</p>@endif
    <p class="muted">Sales include {{ $all($now['delivery']) }} for delivery.@if($now['off']) {{ $all($now['off']) }} was taken off by discounts.@endif @if($now['tax']) They include {{ $all($now['tax']) }} of tax, by the rates you entered.@endif Each currency is counted on its own and never changed into another.@if($now['free']) Not in the sales: {{ $now['free'] }} free {{ $now['free'] === 1 ? 'order' : 'orders' }}.@endif</p>
    @php($peak = max(1, ...array_values($now['days'])))
    @php($slot = 700 / max(1, count($now['days'])))
    <figure class="day-chart">
        <svg viewBox="0 0 700 80" role="img" aria-label="Orders per day, {{ max($now['days']) }} at most" preserveAspectRatio="none">
            @foreach(array_keys($now['days']) as $i => $day)
                @php($h = (int) round(72 * $now['days'][$day] / $peak))
                <rect class="bar-views" x="{{ round($i * $slot + $slot * 0.15, 1) }}" y="{{ 76 - $h }}" width="{{ round($slot * 0.7, 1) }}" height="{{ $h }}"><title>{{ $day }}: {{ $now['days'][$day] }}</title></rect>
            @endforeach
        </svg>
        <figcaption class="muted">Orders per day.</figcaption>
    </figure>
    @if($now['orders'])<details><summary>The days with orders, as a list</summary><ul class="plain-list">@foreach(array_filter($now['days']) as $day => $count)<li>{{ \Illuminate\Support\Carbon::parse($day)->format('j F Y') }}: {{ $count }}</li>@endforeach</ul></details>@endif
</section>
<section class="panel" aria-labelledby="fig-what">
    <h2 id="fig-what">What sold, and where to</h2>
    <div class="analytics-grid">
        <div class="table-scroll"><table><caption>Best sellers, without delivery, before discounts and refunds</caption><thead><tr><th scope="col">Product</th><th scope="col">Pieces</th><th scope="col">Sales</th></tr></thead>
            <tbody>@forelse(array_slice($now['products'], 0, 20) as $p)<tr><td>{{ $p['name'] }}</td><td>{{ $p['pieces'] }}</td><td>{{ $all($p['sales']) }}</td></tr>@empty<tr><td colspan="3">Nothing sold on these days.</td></tr>@endforelse</tbody></table></div>
        <div class="table-scroll"><table><caption>Orders to deliver, by country</caption><thead><tr><th scope="col">Country</th><th scope="col">Orders</th></tr></thead>
            <tbody>@forelse($countries as $country => $orders)<tr><td>{{ $country }}</td><td>{{ $orders }}</td></tr>@empty<tr><td colspan="2">Nothing to deliver on these days, or longer than 13 months ago: we no longer keep those addresses.</td></tr>@endforelse</tbody></table></div>
    </div>
</section>
<section class="panel no-print" aria-labelledby="fig-other">
    <h2 id="fig-other">Other days, and a table to keep</h2>
    <form method="get" action="{{ route('admin.shop.figures') }}" class="inline-form">
        <label>From<input type="date" name="from" required value="{{ $from->toDateString() }}"></label>
        <label>To<input type="date" name="to" required value="{{ $to->toDateString() }}"></label>
        <button>Show these days</button>
    </form>
    <p><a href="{{ route('admin.shop.figures.csv', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Download these figures for Excel (CSV)</a></p>
    <p><button type="button" data-print hidden>Print, or save as PDF</button></p>
</section>
<section class="panel" aria-labelledby="fig-not">
    <h2 id="fig-not">Not counted yet</h2>
    @if(\App\Services\Shop\Finance\Books::isOn())<p>This page counts sales only. Profit, fees and what everything cost you are in the books.@can('shop.books') <a href="{{ route('admin.shop.books') }}">Open the books</a>@endcan</p>
    @else<p>Profit, tax, Paystack’s fees, what printing and posting cost you, and advertising. The site does not know these amounts yet, so it shows no number for them.</p>@endif
</section>
</div>
@endsection
