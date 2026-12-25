@extends('layouts.public')
@section('title', $title.($articles->currentPage() > 1 ? ' · Page '.$articles->currentPage() : '').' | '.config('app.name'))
@section('description', $description.($articles->currentPage() > 1 ? ' Page '.$articles->currentPage().'.' : ''))
@section('canonical', $articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : url()->current())
@section('robots', \App\Support\Robots::for(! $noindex))
{{-- CollectionPage + BreadcrumbList for sections, topics, countries and politics (SEO programme Phase 3). The trail is the
     one the page's kicker shows: Home, the parent section or region, the page itself. Search results have none. --}}
@unless($isSearch)
@php
    $schemaUrl = $category ? $category->url() : url()->current();
    $schemaCrumbs = [['name' => 'Home', 'item' => route('home')]];
    if ($category?->parent) {
        $schemaCrumbs[] = ['name' => $category->parent->name, 'item' => $category->parent->url()];
    } elseif (! $category && ! empty($kickerUrl) && isset($kicker)) {
        $schemaCrumbs[] = ['name' => $kicker, 'item' => $kickerUrl];
    }
    $schemaCrumbs[] = ['name' => $title, 'item' => $schemaUrl];
@endphp
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->collectionPage($articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : $schemaUrl, $title, $description, $schemaCrumbs, $articles->items())])@endsection
@endunless
@push('head')
    @if($category && ! ($category->slug === 'podcast' && $category->parent_id === null))<link rel="alternate" type="application/rss+xml" title="{{ $category->name }} | {{ config('app.name') }}" href="{{ route('section.feed', $category->slug) }}">@endif
    @if($articles->previousPageUrl())<link rel="prev" href="{{ $articles->previousPageUrl() }}">@endif
    @if($articles->nextPageUrl())<link rel="next" href="{{ $articles->nextPageUrl() }}">@endif
@endpush
@section('content')
<header class="section-hero">
    @if(isset($kicker))
        <div class="kicker">The Naija Mirror / @if(! empty($kickerUrl))<a href="{{ $kickerUrl }}">{{ $kicker }}</a>@else{{ $kicker }}@endif</div>
    @else
        <div class="kicker">The Naija Mirror / {{ $category?->parent?->name ?? ($isSearch ? 'Search' : 'Sections') }}</div>
    @endif
    <h1>{{ $title }}</h1>
    @if($category)
        <p>{{ $category->description }}</p>
        @include('partials.hub-pointer', ['category' => $category])
        {{-- Igbo News: the sub-section filter, on the section page and on each sub-section page (App\Support\IgboSection). --}}
        @if(! empty($subsectionFilter))
            <nav class="topic-nav subsection-filter" aria-label="Filter {{ $category->parent?->name ?? $category->name }} by sub-section">
                @foreach($subsectionFilter as $sub)<a href="{{ $sub['url'] }}" @if($sub['current']) aria-current="page" @endif>{{ $sub['name'] }}</a>@endforeach
            </nav>
        @else
            {{-- Sub-sections: a politics one only once it has a visible story (App\Support\PoliticsTopics). --}}
            @php($topics = \App\Support\PoliticsTopics::linkableOnly($category->children))
            @if($topics !== [] || $category->isPolitics())
                <nav class="topic-nav" aria-label="{{ $category->name }} topics">
                    @foreach($topics as $topic)<a href="{{ $topic->url() }}">{{ $topic->name }}</a>@endforeach
                    @if($category->isPolitics())<a href="{{ route('politics.data') }}" class="topic-data">Political database</a>@endif
                </nav>
            @endif
        @endif
        {{-- Region sections (Africa, Asia, Americas; World for Europe and the Pacific): a country filter (config/coverage.php). --}}
        @php($regionPlaces = \App\Support\Coverage::placesForCategory($category))
        @if($regionPlaces !== [])
            <details class="country-filter">
                <summary>Filter by country or territory ({{ array_sum(array_map('count', $regionPlaces)) }})</summary>
                @foreach($regionPlaces as $group => $places)
                    <div class="country-group">
                        @if($group !== '')<h2>{{ $group }}</h2>@endif
                        <nav class="topic-nav" aria-label="{{ $group !== '' ? $group : $category->name }}: countries">
                            @foreach($places as $place)<a href="{{ $place['url'] }}">{{ $place['name'] }}</a>@endforeach
                        </nav>
                    </div>
                @endforeach
            </details>
        @endif
    @elseif($description && ! $isSearch)
        <p>{{ $description }}</p>
        @if(! empty($note))<p class="muted">{{ $note }}</p>@endif
        @if(! empty($statesUrl))<nav class="topic-nav" aria-label="Nigeria by state"><a href="{{ $statesUrl }}">News by state: the 36 states and the FCT</a></nav>@endif
    @endif
    @if($isSearch)
        <form action="{{ route('search') }}" method="get" role="search" class="inline-form search-large">
            <label class="sr" for="search-page">Search articles</label>
            <input id="search-page" type="search" name="q" maxlength="120" value="{{ is_string(request('q')) ? request('q') : '' }}">
            <button>Search</button>
        </form>
        @if(request()->filled('q'))<p class="muted" role="status">{{ $articles->total() }} {{ \Illuminate\Support\Str::plural('result', $articles->total()) }}</p>
            @if(($orders ?? false) && $articles->total() > 1)
                <nav class="topic-nav" aria-label="Order of the results">
                    <a href="{{ route('search', ['q' => request('q')]) }}" @unless($newest) aria-current="true"@endunless>Best match</a>
                    <a href="{{ route('search', ['q' => request('q'), 'sort' => 'new']) }}" @if($newest) aria-current="true"@endif>Newest</a>
                </nav>
            @endif
        @endif
    @endif
</header>
@if($articles->isEmpty())
    <div class="story-grid">
        <p>{{ $isSearch ? (request()->filled('q') ? 'No articles match your search.' : 'Enter at least two characters to search.') : ($emptyText ?? 'No published articles yet.') }}</p>
        @if($isSearch && request()->filled('q'))<p class="muted page-links">Try a shorter or different word, or <a href="{{ route('sections') }}">browse every section</a>.</p>@endif
    </div>
@elseif($isSearch)
    {{-- A heading between the page title (h1) and the result headlines (h3), so the outline has no gap. --}}
    <section aria-labelledby="results-title">
        <h2 class="sr" id="results-title">Results</h2>
        <div class="story-rows">@foreach($articles as $item)@include('partials.story-row', ['when' => 'date'])@endforeach</div>
    </section>
@elseif(($layout ?? null) === 'days')
    @include('partials.story-days')
@else
    @include('partials.story-listing')
@endif
{{ $articles->links() }}
@include('partials.placement', ['slot' => 'listing-inline'])
@endsection
