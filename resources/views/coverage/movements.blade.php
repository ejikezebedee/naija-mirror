{{-- The Autonomist Movements hub and its country pages: news only (owner's decision of 2026-12-12, MV-9). --}}
@extends('layouts.public')
@section('title', $title.($articles->currentPage() > 1 ? ' · Page '.$articles->currentPage() : '').' | '.config('app.name'))
@section('description', $title.': the latest news from The Naija Mirror.')
@section('canonical', $articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : $canonical)
@section('robots', config('site.indexable') && ! $noindex ? 'index,follow' : 'noindex,follow')
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->collectionPage($articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : $canonical, $title, $title.': the latest news from The Naija Mirror.', array_values(array_filter([['name' => 'Home', 'item' => route('home')], $canonical !== route('movements') ? ['name' => 'Autonomist Movements', 'item' => route('movements')] : null, ['name' => $title, 'item' => $canonical]])), $articles->items())])@endsection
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
@if($articles->isEmpty())
    <div class="story-grid"><p>No stories yet.</p></div>
@else
    @include('partials.story-listing')
@endif
{{ $articles->links() }}
@endsection
