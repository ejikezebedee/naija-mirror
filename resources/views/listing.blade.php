@extends('layouts.public')
@section('title', $title.($articles->currentPage() > 1 ? ' · Page '.$articles->currentPage() : '').' | '.config('app.name'))
@section('description', $description)
@section('canonical', $articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : url()->current())
@section('robots', config('site.indexable') && ! $noindex ? 'index,follow' : 'noindex,follow')
@push('head')
    @if($articles->previousPageUrl())<link rel="prev" href="{{ $articles->previousPageUrl() }}">@endif
    @if($articles->nextPageUrl())<link rel="next" href="{{ $articles->nextPageUrl() }}">@endif
@endpush
@section('content')
<header class="section-hero">
    <div class="kicker">The Naija Mirror / {{ $category?->parent?->name ?? ($isSearch ? 'Search' : 'Sections') }}</div>
    <h1>{{ $title }}</h1>
    @if($category)
        <p>{{ $category->description }}</p>
        @if($category->children->count())
            <nav class="topic-nav" aria-label="{{ $category->name }} topics">
                @foreach($category->children as $topic)<a href="{{ $topic->url() }}">{{ $topic->name }}</a>@endforeach
                @if($category->isPolitics())<a href="{{ route('politics.data') }}" class="topic-data">Political database</a>@endif
            </nav>
        @endif
    @elseif($description && ! $isSearch)
        <p>{{ $description }}</p>
    @endif
    @if($isSearch)
        <form action="{{ route('search') }}" method="get" role="search" class="inline-form search-large">
            <label class="sr" for="search-page">Search articles</label>
            <input id="search-page" type="search" name="q" maxlength="120" value="{{ is_string(request('q')) ? request('q') : '' }}">
            <button>Search</button>
        </form>
        @if(request()->filled('q'))<p class="muted" role="status">{{ $articles->total() }} {{ \Illuminate\Support\Str::plural('result', $articles->total()) }}</p>@endif
    @endif
</header>
<div class="story-grid">
    @forelse($articles as $item)
        @include('partials.card')
    @empty
        <p>{{ $isSearch ? (request()->filled('q') ? 'No articles match your search.' : 'Enter at least two characters to search.') : 'No published articles yet.' }}</p>
    @endforelse
</div>
{{ $articles->links() }}
@include('partials.placement', ['slot' => 'listing-inline'])
@endsection
