@extends('layouts.public')
@section('title', 'Search the political database | '.config('app.name'))
@section('description', 'Search verified records of people, parties, institutions, officeholders, legislation and elections.')
@section('canonical', route('politics.data.search'))
@section('robots', 'noindex,follow')
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <span>Search</span></nav>
    <header class="section-hero">
        <p class="kicker">Reference</p>
        <h1>Search the political database</h1>
        <p class="standfirst">Only records verified by our newsroom against an official source are searched.</p>
    </header>

    @if($filterErrors->any())
        <div class="error" role="alert"><p>Some filters were not recognised and were ignored:</p><ul>@foreach($filterErrors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif

    <form method="get" action="{{ route('politics.data.search') }}" class="pol-filters" role="search">
        <label>Name or keyword<input name="q" type="search" maxlength="100" value="{{ $filters['q'] ?? '' }}"></label>
        <label>Record type<select name="type"><option value="">All types</option>
            @foreach(\App\Http\Controllers\Politics\DirectoryController::TYPES as $key => $label)<option value="{{ $key }}" @selected(($filters['type'] ?? null) === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Country<select name="country"><option value="">Any</option>
            @foreach($countries as $c)<option value="{{ $c->slug }}" @selected(($filters['country'] ?? null) === $c->slug)>{{ $c->name }}</option>@endforeach
        </select></label>
        <label>Party<select name="party"><option value="">Any</option>
            @foreach($parties as $p)<option value="{{ $p->slug }}" @selected(($filters['party'] ?? null) === $p->slug)>{{ $p->name }}</option>@endforeach
        </select></label>
        <label>Branch (institutions)<select name="branch"><option value="">Any</option>
            @foreach(\App\Models\PoliticalInstitution::BRANCHES as $key => $label)<option value="{{ $key }}" @selected(($filters['branch'] ?? null) === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Year<input name="year" type="number" min="1900" max="2100" inputmode="numeric" value="{{ $filters['year'] ?? '' }}"></label>
        <label>Officeholders<select name="status"><option value="">Current and former</option>
            <option value="current" @selected(($filters['status'] ?? null) === 'current')>Current only</option>
            <option value="former" @selected(($filters['status'] ?? null) === 'former')>Former only</option>
        </select></label>
        <div><button class="primary">Search</button> <a href="{{ route('politics.data.search') }}">Clear</a></div>
    </form>

    @if(! $searching)
        <p class="muted">Enter a name or choose a filter to search.</p>
    @elseif(array_sum($counts) === 0)
        <p class="notice" role="status">No verified records match your search.</p>
    @else
        @foreach($results as $type => $items)
            @if($counts[$type] > 0)
                <section class="pol-section" aria-labelledby="res-{{ $type }}">
                    <h2 id="res-{{ $type }}">{{ \App\Http\Controllers\Politics\DirectoryController::TYPES[$type] }} <span class="pol-count">({{ number_format($counts[$type]) }})</span></h2>
                    <ul class="pol-list">
                        @foreach($items as $record)
                            <li>
                                @if($type === 'offices')
                                    <a href="{{ $record->url() }}">{{ $record->figure->name }}</a>, {{ $record->title }}@if($record->jurisdiction) ({{ $record->jurisdiction }})@endif · {{ $record->period() }}
                                @else
                                    <a href="{{ $record->url() }}">{{ $record->name ?? $record->title }}</a>
                                    @if($type === 'people' && $record->current_role) · {{ $record->current_role }}@endif
                                    @if($type === 'elections' && $record->election_date) · {{ $record->election_date->format('j M Y') }}@endif
                                    @if($type === 'institutions') · {{ $record->branchLabel() }}@endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if($items instanceof \Illuminate\Contracts\Pagination\Paginator){{ $items->links() }}
                    @elseif($counts[$type] > $items->count())<p><a href="{{ route('politics.data.search', array_merge($filters, ['type' => $type])) }}">Show all {{ number_format($counts[$type]) }}</a></p>@endif
                </section>
            @endif
        @endforeach
    @endif
</article>
@endsection
