@extends('layouts.public')
@section('title', $title.($episodes->currentPage() > 1 ? ' · Page '.$episodes->currentPage() : '').' | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit($description, 160))
@section('canonical', $episodes->currentPage() > 1 ? $episodes->url($episodes->currentPage()) : route('podcast'))
@section('robots', config('site.indexable') && $episodes->total() > 0 ? 'index,follow' : 'noindex,follow')
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->podcastSeries($description, $episodes->currentPage() > 1 ? $episodes->url($episodes->currentPage()) : route('podcast'))])@endsection
@push('head')
    <link rel="alternate" type="application/rss+xml" title="{{ $title }}" href="{{ route('podcast.feed') }}">
    @if($episodes->previousPageUrl())<link rel="prev" href="{{ $episodes->previousPageUrl() }}">@endif
    @if($episodes->nextPageUrl())<link rel="next" href="{{ $episodes->nextPageUrl() }}">@endif
@endpush
@section('content')
<header class="section-hero podcast-hero">
    <img class="podcast-art" src="{{ \App\Support\Podcast::artworkThumbUrl() }}" width="240" height="240" alt="">
    <div>
        <div class="kicker">The Naija Mirror / Podcast</div>
        <h1>{{ $title }}</h1>
        <p>{{ $description }}</p>
        <p class="podcast-subscribe">Listen here, or follow the show in your podcast app: <a href="{{ route('podcast.feed') }}">podcast feed (RSS)</a>.
            <span class="muted">Copy that link into your app’s “add a show by URL” option.</span></p>
    </div>
</header>
<section class="episode-list" aria-label="Episodes">
    @forelse($episodes as $episode)
        @include('partials.episode', ['episode' => $episode, 'level' => 2])
    @empty
        <p>No episodes yet. The first episode will appear here as soon as it is published.</p>
    @endforelse
</section>
{{ $episodes->links() }}
@endsection
