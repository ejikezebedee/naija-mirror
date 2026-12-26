@extends('layouts.admin')
@section('title', 'Compare')
@section('content')
@php($M = \App\Support\Money::class)
@php($line = fn (array $l) => ucfirst($l['kind']).' of '.$M::label($l['amount'], $l['currency']).' on '.\Illuminate\Support\Carbon::parse($l['day'])->format('j M Y').($l['reference'] === '' ? '' : ', number '.$l['reference']).' (line '.$l['line'].')')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.books') }}">Books</a></div><h1>Compare</h1><p>Does the list of your payment company or your bank say the same as this site? The site asks Paystack about every payment on its own, every day. This is the second look, with your own table.</p></div></div>
@include('admin.shop.books-links')
@if($result)
<section class="panel" aria-labelledby="cmp-result" role="status"><h2 id="cmp-result">What we found</h2>
    <p>{{ $result['same'] }} {{ $result['same'] === 1 ? 'line is' : 'lines are' }} the same here.</p>
    @if($result['different'] !== [])<h3>Different</h3><ul class="plain-list">@foreach($result['different'] as $d)<li>{{ $line($d['line']) }}. {{ $d['here'] }} @can('shop.orders')<a class="plain-link" href="{{ route('admin.shop.order', $d['order']) }}">Open the order<span class="sr"> of line {{ $d['line']['line'] }}</span></a>@endcan</li>@endforeach</ul>@endif
    @if($result['notHere'] !== [])<h3>In your table and not here</h3><p>A payout is here only when you <a class="plain-link" href="{{ route('admin.shop.books.costs', ['kind' => 'payout']) }}">wrote it down</a>.</p><ul class="plain-list">@foreach($result['notHere'] as $l)<li>{{ $line($l) }}</li>@endforeach</ul>@endif
    @if($result['notThere']->isNotEmpty())<h3>Paid here and not in your table</h3><ul class="plain-list">@foreach($result['notThere'] as $t)<li>Order {{ $t->order->number() }}, {{ $t->amount() }}, {{ $t->paid_at->format('j M Y') }}</li>@endforeach</ul>@endif
    @if($result['different'] === [] && $result['notHere'] === [] && $result['notThere']->isEmpty())<p><strong>Everything agrees.</strong></p>@endif
</section>
@endif
@if(\App\Services\Shop\Finance\Books::isOn())
<form class="panel" method="post" action="{{ route('admin.shop.books.compared') }}" enctype="multipart/form-data">@csrf<h2>{{ $result ? 'Compare another table' : 'Your table' }}</h2>
    <label>Table (CSV, at most 2 MB)<input type="file" name="table" accept=".csv,text/csv" required></label>
    <button class="primary">Compare</button>
    <p class="muted">Your table is only read. The site does not keep it and changes nothing.</p></form>
@endif
<section class="panel" aria-labelledby="cmp-form"><h2 id="cmp-form">What the table must look like</h2>
    <p>Open the file of your payment company or bank in Excel, and give the columns these names. Leave the others out. Save it as CSV.</p>
    <div class="table-scroll"><table><thead><tr>@foreach(\App\Services\Shop\Finance\Comparison::HEADINGS as $h)<th scope="col">{{ $h }}</th>@endforeach</tr></thead><tbody>
        <tr><td>payment</td><td>2026-12-24</td><td>the number of the payment</td><td>NGN</td><td>8500.00</td><td>227.50</td></tr>
        <tr><td>refund</td><td>2026-12-27</td><td>the number of the payment</td><td>NGN</td><td>8500.00</td><td></td></tr>
        <tr><td>payout</td><td>2026-12-28</td><td></td><td>NGN</td><td>50000.00</td><td></td></tr></tbody></table></div>
    <p class="muted">A payout is what the payment company sent to your bank. The amounts here are only examples. We have no proven sample of Paystack’s own file, so the site does not claim to read it as it is.</p>
</section>
@endsection
