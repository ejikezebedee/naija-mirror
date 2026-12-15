@extends('layouts.advertiser')
@section('title', 'Campaigns')
@section('content')
@php($money = fn ($kobo) => \App\Models\AdInvoice::money((int) $kobo))
<div class="admin-heading">
    <div><div class="kicker">Advertiser portal</div><h1>{{ $advertiser->name }}</h1>
        <p>Book campaigns, upload adverts and follow how they perform. Every campaign and advert is checked by our advertising team before it appears. Adverts are labelled “Advertisement”, shown next to sections you choose (never targeted at individual readers), and counted only when they are actually on screen.</p></div>
    <div><a class="primary" href="{{ route('advertiser.campaigns.create') }}">+ Book a campaign</a></div>
</div>

@if($unpaid->isNotEmpty())
<section class="panel" aria-labelledby="dash-unpaid">
    <h2 id="dash-unpaid">Invoices to pay</h2>
    <ul>@foreach($unpaid as $invoice)<li><a href="{{ route('advertiser.invoices.show', $invoice->id) }}">Invoice {{ $invoice->number }}</a>: {{ $money($invoice->totalKobo()) }}@if($invoice->due_on), due {{ $invoice->due_on->format('j F Y') }}@endif</li>@endforeach</ul>
</section>
@endif

<section class="panel" aria-labelledby="dash-campaigns">
    <h2 id="dash-campaigns">Your campaigns</h2>
    @if($campaigns->isEmpty())
        <p>No campaigns yet. <a href="{{ route('advertiser.campaigns.create') }}">Book your first campaign</a>.</p>
    @else
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Campaign</th><th scope="col">Status</th><th scope="col">Dates (UTC)</th><th scope="col">Adverts</th><th scope="col">Impressions</th><th scope="col">Clicks</th><th scope="col">Budget</th></tr></thead>
        <tbody>
        @foreach($campaigns as $c)
            @php($s = $stats[$c->id] ?? null)
            <tr><td><a href="{{ route('advertiser.campaigns.show', $c->id) }}">{{ $c->name }}</a></td>
                <td><span class="pill">{{ $c->statusLabel() }}</span></td>
                <td>{{ $c->starts_at?->format('j M') ?? 'on approval' }} – {{ $c->ends_at?->format('j M Y') ?? 'open' }}</td>
                <td>{{ $c->creatives_count }}</td>
                <td>{{ number_format((int) ($s->impressions ?? 0)) }}</td>
                <td>{{ number_format((int) ($s->clicks ?? 0)) }}</td>
                <td>{{ $c->budget_kobo !== null ? $money($c->budget_kobo) : '—' }}</td></tr>
        @endforeach
        </tbody>
    </table></div>
    @endif
</section>
@endsection
