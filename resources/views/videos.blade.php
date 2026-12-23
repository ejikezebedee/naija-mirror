@extends('layouts.public')
@php($summary = 'Videos from The Naija Mirror: reports, interviews and documentaries.')
@php($here = $videos->currentPage() > 1 ? $videos->url($videos->currentPage()) : route('videos'))
@section('title', 'Watch'.($videos->currentPage() > 1 ? ' · Page '.$videos->currentPage() : '').' | '.config('app.name'))
@section('description', $summary)
@section('canonical', $here)
@section('robots', \App\Support\Robots::for($videos->total() > 0))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->collectionPage($here, 'Watch', $summary, [['name' => 'Home', 'item' => route('home')], ['name' => 'Watch', 'item' => route('videos')]], $videos->items())])@endsection
@push('head')
    @if($videos->previousPageUrl())<link rel="prev" href="{{ $videos->previousPageUrl() }}">@endif
    @if($videos->nextPageUrl())<link rel="next" href="{{ $videos->nextPageUrl() }}">@endif
@endpush
@section('content')
@php($first = $videos->currentPage() === 1 ? $videos->first() : null)
<header class="room-title"><h1>Watch</h1>@include('partials.youtube-button')</header>
@if($first)
    <section class="room-band" aria-label="Newest video">@include('partials.video-card', ['item' => $first, 'large' => true, 'level' => 2])</section>
@endif
@foreach($shelves as $shelf)
    <section class="room-shelf" aria-labelledby="shelf-{{ $shelf['slug'] }}">
        <div class="room-head">
            <h2 id="shelf-{{ $shelf['slug'] }}"><a href="{{ route('tag', $shelf['slug']) }}">{{ $shelf['title'] }}</a></h2>
            <a class="room-more" href="{{ route('tag', $shelf['slug']) }}">All {{ mb_strtolower($shelf['title']) }}</a>
        </div>
        <div class="shelf-row" tabindex="0" role="group" aria-label="{{ $shelf['title'] }}">@foreach($shelf['stories'] as $item)@include('partials.video-card', ['large' => false])@endforeach</div>
    </section>
@endforeach
@php($rest = $first ? $videos->getCollection()->slice(1) : $videos->getCollection())
@if($rest->isNotEmpty())
    <section class="room-shelf" aria-labelledby="more-videos">
        <div class="room-head"><h2 id="more-videos">{{ $first ? 'More videos' : 'Videos' }}</h2></div>
        <div class="video-row">@foreach($rest as $item)@include('partials.video-card', ['large' => false])@endforeach</div>
    </section>
@elseif(! $first)
    <p class="room-empty">The first video will appear here as soon as it is published.</p>
@endif
{{ $videos->links() }}
@endsection
