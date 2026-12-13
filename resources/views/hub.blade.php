@extends('layouts.public')
{{-- A durable coverage hub (config/hubs.php, App\Http\Controllers\Public\HubController). --}}
@section('title', $hub['title'].' | '.config('app.name'))
@section('description', $hub['description'])
@section('canonical', route('hub', $slug))
@section('robots', config('site.indexable') && ! $noindex ? 'index,follow,max-image-preview:large' : 'noindex,follow')
@php
    $crumbs = [['name' => 'Home', 'item' => route('home')]];
    if ($parentLink) { $crumbs[] = ['name' => $parentLink['label'], 'item' => $parentLink['url']]; }
    $crumbs[] = ['name' => $hub['title'], 'item' => route('hub', $slug)];
    $schema = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'CollectionPage', '@id' => route('hub', $slug).'#page', 'url' => route('hub', $slug), 'name' => $hub['title'], 'description' => $hub['description'],
            'isPartOf' => ['@type' => 'WebSite', 'url' => route('home'), 'name' => config('app.name')],
            'publisher' => ['@type' => 'NewsMediaOrganization', 'name' => config('app.name'), 'url' => route('home')]],
        ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1] + $c, $crumbs, array_keys($crumbs))],
    ]];
@endphp
@section('schema')<script type="application/ld+json">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>@endsection
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="hub-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('home') }}">Home</a>@if($parentLink) &rsaquo; <a href="{{ $parentLink['url'] }}">{{ $parentLink['label'] }}</a>@endif &rsaquo; <span aria-current="page">{{ $hub['title'] }}</span></nav>
    <header class="section-hero">
        <p class="kicker">{{ $hub['kicker'] }}</p>
        <h1>{{ $hub['title'] }}</h1>
        @foreach($hub['intro'] as $paragraph)<p class="hub-intro">{{ $paragraph }}</p>@endforeach
        <p class="hub-desk">Kept by the <strong>{{ $hub['desk'] }}</strong> of The Naija Mirror Newsroom. <a href="{{ route('policy') }}">How we work</a> · <a href="{{ route('corrections') }}">Corrections</a> · <a href="{{ route('contact') }}">Send us a tip</a></p>
    </header>

    @if($hasTrackers)
        <section class="hub-section" aria-labelledby="hub-tracker">
            <h2 id="hub-tracker" class="hub-heading">Tracker: public projects in {{ implode(', ', array_slice($hub['trackers'], 0, -1)) }} and {{ last($hub['trackers']) }}</h2>
            @if($projects->isEmpty())
                <p class="notice" role="status">The first verified records are being added. A project appears here only after our newsroom has checked it against an official document, such as a budget, a contract award or a government statement. <a href="{{ route('accountability.report') }}">Tell us about a project in your area.</a></p>
            @else
                @include('accountability.partials.project-table', ['projects' => $projects, 'caption' => 'Verified public projects: responsible office, promise, verified amount, status and latest documented update'])
            @endif
            @if($promises->isNotEmpty())
                <h3>Promises we are tracking</h3>
                <ul class="pol-list">@foreach($promises as $p)<li><a href="{{ $p->url() }}">{{ $p->title }}</a> <span class="muted">{{ $p->who() }} · {{ $p->statusLabel() }}</span></li>@endforeach</ul>
            @endif
        </section>
    @endif

    @if($elections->isNotEmpty())
        <section class="hub-section" aria-labelledby="hub-elections">
            <h2 id="hub-elections" class="hub-heading">Election records</h2>
            <p class="muted">From our political database. Each record is checked against the official source shown on its page.</p>
            <ul class="pol-list">@foreach($elections as $e)<li><a href="{{ $e->url() }}">{{ $e->name }}</a> <span class="muted">{{ $e->typeLabel() }}@if($e->election_date) · {{ $e->election_date->format('j F Y') }}@endif</span></li>@endforeach</ul>
        </section>
    @endif

    @if($key->isNotEmpty())
        <section class="hub-section" aria-labelledby="hub-key">
            <h2 id="hub-key" class="hub-heading">Key stories</h2>
            <p class="muted">Our latest explainers, analysis and fact checks on this subject.</p>
            <div class="story-grid">@foreach($key as $item)@include('partials.card')@endforeach</div>
        </section>
    @endif

    <section class="hub-section" aria-labelledby="hub-latest">
        <h2 id="hub-latest" class="hub-heading">Latest reporting</h2>
        @if($latest->isEmpty() && $key->isEmpty())
            <p class="notice" role="status">Coverage is coming. {{ $hub['empty'] }}</p>
        @elseif($latest->isEmpty())
            <p class="muted">The stories above are all we have published on this subject so far.</p>
        @else
            <ul class="hub-list">
                @foreach($latest as $item)
                    <li><a href="{{ $item->url() }}">{{ $item->title }}</a>
                        <span class="muted"><span class="kind kind-{{ $item->kind->value }}">{{ $item->kind->label() }}</span> · {{ $item->category->name }} · <time datetime="{{ $item->publish_at->toAtomString() }}">{{ $item->publish_at->setTimezone(config('site.display_timezone'))->format('j M Y') }}</time></span></li>
                @endforeach
            </ul>
        @endif
    </section>

    @if($more !== [])
        <nav class="hub-section" aria-labelledby="hub-more">
            <h2 id="hub-more" class="hub-heading">More on this subject</h2>
            <ul class="topic-nav hub-more">@foreach($more as $link)<li><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>@endforeach</ul>
        </nav>
    @endif
</article>
@endsection
