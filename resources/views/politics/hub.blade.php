@extends('layouts.public')
@section('title', 'Political database | '.config('app.name'))
@section('description', 'Parties, people, legislation and elections, each tied to an official source and checked by our newsroom before it is published.')
@section('canonical', route('politics.data'))
@section('robots', \App\Support\Robots::for(array_sum($counts) > 0))
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <header class="section-hero">
        <p class="kicker">Reference</p>
        <h1>Political database</h1>
        <p class="standfirst">A reference library of parties, people, legislation and elections. Every record cites an official source and shows the date we retrieved it. A named member of our newsroom checks each record against that source before it appears here.</p>
    </header>

    <section class="pol-section" aria-labelledby="pol-how">
        <h2 id="pol-how">How to read this database</h2>
        <ul class="pol-list">
            <li>Facts such as dates, stages and vote counts are taken from the official source shown on each page.</li>
            <li>Text labelled &ldquo;Summary by The Naija Mirror&rdquo; is our own plain-language description, not an official statement.</li>
            <li>Election figures always carry their status in words. Provisional figures are not final.</li>
            <li>If we have not verified a record it is not shown. Where information is disputed or incomplete, the record says so rather than presenting speculation as fact.</li>
            <li>Affiliations, officeholders and election information can change. Each record shows the date we last verified it.</li>
        </ul>
        <p>This database is for information only. It is not a voting recommendation or an endorsement of any party or candidate.</p>
        <p>If you find an inaccurate or outdated entry, please <a href="{{ route('contact', ['category' => 'corrections']) }}">tell us, with supporting evidence</a>.</p>
    </section>

    <form method="get" action="{{ route('politics.data.search') }}" class="inline-form pol-hub-search" role="search">
        <label class="sr" for="pol-q">Search the political database</label>
        <input id="pol-q" name="q" type="search" maxlength="100" placeholder="Search people, parties, institutions, laws, elections">
        <button>Search</button>
        <a href="{{ route('politics.data.search') }}">Filters</a>
    </form>

    @if(array_sum($counts) === 0)
        <p class="notice" role="note">No verified records are currently available. This database will be updated as records are reviewed.</p>
    @endif

    <section class="pol-section" aria-labelledby="pol-countries">
        <h2 id="pol-countries">Countries</h2>
        @forelse($countries as $country)
            @if($loop->first)<ul class="pol-grid">@endif
            <li><a href="{{ $country->url() }}">{{ $country->name }}</a></li>
            @if($loop->last)</ul>@endif
        @empty
            <p class="muted">No countries have been added yet.</p>
        @endforelse
    </section>

    @foreach(['parties' => 'Political parties', 'people' => 'People', 'institutions' => 'Institutions', 'legislation' => 'Legislation', 'elections' => 'Elections'] as $key => $heading)
        <section class="pol-section" aria-labelledby="pol-{{ $key }}">
            <h2 id="pol-{{ $key }}">{{ $heading }} <span class="pol-count">({{ number_format($counts[$key]) }})</span></h2>
            @if($key === 'legislation')<p><a href="{{ route('politics.data.legislation') }}">Browse and filter all legislation</a></p>@endif
            @forelse($lists[$key] as $record)
                @if($loop->first)<ul class="pol-list">@endif
                <li><a href="{{ $record->url() }}">{{ $record->name ?? $record->title }}</a></li>
                @if($loop->last)</ul>@endif
            @empty
                <p class="muted">No verified records yet.</p>
            @endforelse
        </section>
    @endforeach
</article>
@endsection
