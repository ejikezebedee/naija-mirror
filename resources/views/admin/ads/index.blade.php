@extends('layouts.admin')
@section('title', 'Advertising')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Commercial / Advertising</div><h1>Advertising</h1>
        <p>Campaigns sold directly to advertisers. Adverts are first-party images, clearly labelled, targeted only by place, section and topic (never by person), and counted only when they are actually on screen. When no campaign fits a place, the house placement from "Ad placements" shows.</p></div>
    <div><a class="primary" href="{{ route('admin.ads.create') }}">+ New campaign</a> @can('ads.invoices')<a href="{{ route('admin.ads.invoices') }}">Invoices →</a>@endcan</div>
</div>

<section class="panel" aria-labelledby="ads-campaigns">
    <h2 id="ads-campaigns">Campaigns</h2>
    @if($campaigns->isEmpty())
        <p>No campaigns yet. Add the advertiser below, then create a campaign.</p>
    @else
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Campaign</th><th scope="col">Advertiser</th><th scope="col">Status</th><th scope="col">Dates (UTC)</th><th scope="col">Adverts</th><th scope="col">Impressions</th><th scope="col">Clicks</th><th scope="col">CTR</th></tr></thead>
        <tbody>
        @foreach($campaigns as $c)
            @php($s = $stats[$c->id] ?? null)
            <tr><td><a href="{{ route('admin.ads.campaign', $c) }}">{{ $c->name }}</a></td><td>{{ $c->advertiser->name }}</td>
                <td><span class="pill">{{ $c->statusLabel() }}</span></td>
                <td>{{ $c->starts_at?->format('j M') ?? 'now' }} – {{ $c->ends_at?->format('j M Y') ?? 'open' }}</td>
                <td>{{ $c->creatives_count }}</td>
                <td>{{ number_format((int) ($s->impressions ?? 0)) }}@if($c->impression_cap) <span class="muted">/ {{ number_format($c->impression_cap) }}</span>@endif</td>
                <td>{{ number_format((int) ($s->clicks ?? 0)) }}</td>
                <td>{{ ($s->impressions ?? 0) > 0 ? number_format(100 * $s->clicks / $s->impressions, 2).'%' : '—' }}</td></tr>
        @endforeach
        </tbody>
    </table></div>
    @endif
</section>

<section class="panel" aria-labelledby="ads-advertisers">
    <h2 id="ads-advertisers">Advertisers</h2>
    <details @if($advertisers->isEmpty()) open @endif><summary><strong>Add an advertiser</strong></summary>
        <form method="post" action="{{ route('admin.ads.advertisers.store') }}">
            @csrf
            @include('admin.ads.partials.advertiser-fields', ['a' => null])
            <button class="primary">Add advertiser</button>
        </form>
    </details>
    @foreach($advertisers as $a)
        <details class="ads-advertiser"><summary>{{ $a->name }} <span class="muted">· {{ $a->campaigns_count }} {{ $a->campaigns_count === 1 ? 'campaign' : 'campaigns' }}@unless($a->is_active) · inactive @endunless</span></summary>
            <form method="post" action="{{ route('admin.ads.advertisers.update', $a) }}">
                @csrf @method('put')
                @include('admin.ads.partials.advertiser-fields', ['a' => $a])
                <label class="check"><input type="checkbox" name="is_active" value="1" @checked($a->is_active)> Active</label>
                <button>Save</button>
            </form>
        </details>
    @endforeach
</section>
@endsection
