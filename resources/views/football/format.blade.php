@extends('layouts.public')
@php($name = \App\Support\TransferMirror::NAME)
@php($page = $articles->currentPage())
@php($here = $page > 1 ? $articles->url($page) : route('football.format', $format))
@section('title', $title.' | '.$name.($page > 1 ? ' · Page '.$page : '').' | '.config('app.name'))
@section('description', $description.($page > 1 ? ' Page '.$page.'.' : ''))
@section('canonical', $here)
@section('robots', \App\Support\Robots::for($articles->total() > 0))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->collectionPage($here, $title.', '.$name, $description, [['name' => 'Home', 'item' => route('home')], ['name' => $category->parent->name, 'item' => $category->parent->url()], ['name' => $name, 'item' => route('football')], ['name' => $title, 'item' => route('football.format', $format)]], $articles->items())])@endsection
@push('head')
    <link rel="alternate" type="application/rss+xml" title="{{ $name }} | {{ config('app.name') }}" href="{{ route('section.feed', $category->slug) }}">
    @if($articles->previousPageUrl())<link rel="prev" href="{{ $articles->previousPageUrl() }}">@endif
    @if($articles->nextPageUrl())<link rel="next" href="{{ $articles->nextPageUrl() }}">@endif
@endpush
@section('content')
@include('football._head')
@if($articles->isEmpty())
    <p class="tm-empty">No story here yet. <a href="{{ route('football') }}">Go to the front page of {{ $name }}</a></p>
@elseif($format === \App\Support\TransferMirror::RADAR)
    <section class="tm-shelf tm-shelf-transfer-radar" aria-label="Reports">
        <div class="tm-shelf-head"><p><strong>These are reports, not confirmed deals.</strong> The sign shows how far each one is said to be.</p></div>
        @include('football._radar', ['items' => $articles, 'level' => 2])
        @include('partials.transfer-key')
    </section>
@elseif($format === \App\Support\TransferMirror::SEALED)
    <section class="tm-shelf tm-shelf-deal-sealed" aria-labelledby="tm-sealed">
        <div class="tm-shelf-head"><h2 id="tm-sealed" translate="no">DEAL SEALED!</h2></div>
        @include('football._sealed', ['items' => $articles, 'level' => 3])
    </section>
@else
    <div class="tm-list">@include('partials.story-listing', ['square' => true, 'sideImages' => true])</div>
@endif
{{ $articles->links() }}
@include('partials.placement', ['slot' => 'listing-inline'])
@endsection
