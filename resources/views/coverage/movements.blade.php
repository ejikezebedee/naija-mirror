{{-- The Autonomist Movements hub and its country pages: news only (owner's decision of 2026-12-12, MV-9). --}}
@extends('layouts.public')
@section('title', $title.($articles->currentPage() > 1 ? ' · Page '.$articles->currentPage() : '').' | '.config('app.name'))
@section('description', $title.': the latest news from The Naija Mirror.')
@section('canonical', $articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : $canonical)
@section('robots', config('site.indexable') && ! $noindex ? 'index,follow' : 'noindex,follow')
@push('head')
    @if($articles->previousPageUrl())<link rel="prev" href="{{ $articles->previousPageUrl() }}">@endif
    @if($articles->nextPageUrl())<link rel="next" href="{{ $articles->nextPageUrl() }}">@endif
@endpush
@section('content')
<header class="section-hero">
    <div class="kicker">The Naija Mirror / @if($current !== null)<a href="{{ route('movements') }}">Autonomist Movements</a>@else Sections @endif</div>
    <h1>{{ $title }}</h1>
    @if($filters !== [])
        <nav class="topic-nav" aria-label="Filter stories by country">
            @if($current !== null)<a href="{{ route('movements') }}">All stories</a>@endif
            @foreach($filters as $filter)<a href="{{ $filter['url'] }}" @if($current === $filter['slug']) aria-current="page" @endif>{{ $filter['name'] }}</a>@endforeach
        </nav>
    @endif
</header>
<div class="story-grid">
    @forelse($articles as $item)
        @include('partials.card')
    @empty
        <p>No stories yet.</p>
    @endforelse
</div>
{{ $articles->links() }}
@endsection
