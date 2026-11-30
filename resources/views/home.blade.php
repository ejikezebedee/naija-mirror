@extends('layouts.public')
@section('title', config('app.name').' · '.config('site.tagline'))
@section('canonical', route('home'))
@section('schema')<script type="application/ld+json">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>@endsection
@section('content')
<h1 class="sr">{{ config('app.name') }}: front page</h1>
<div class="section-heading"><span class="kicker">The front page</span><span>Reporting · Analysis · Perspectives</span></div>
<div class="lead-grid">
    <section class="lead" aria-label="Lead story">
        @if($featured)
            <div class="kicker">{{ $featured->category->name }} <span class="kind kind-{{ $featured->kind->value }}">{{ $featured->kind->label() }}</span></div>
            <h2 class="lead-title"><a href="{{ $featured->url() }}">{{ $featured->title }}</a></h2>
            <p class="standfirst">{{ $featured->excerpt }}</p>
            @if($featured->leadMedia?->isPublic())
                <a href="{{ $featured->url() }}" tabindex="-1" aria-hidden="true">{!! \App\Services\Content\Renderers\MediaImageRenderer::picture($featured->leadMedia, '', '(min-width: 1000px) 860px, 100vw', false) !!}</a>
            @elseif($featured->imageUrl())
                <a href="{{ $featured->url() }}" tabindex="-1" aria-hidden="true"><img class="hero-image" src="{{ $featured->imageUrl() }}" width="800" height="480" alt="" fetchpriority="high"></a>
            @endif
            <p class="byline">By {{ $featured->author->name }} · {{ $featured->readingMinutes() }} min read</p>
        @else
            <h2 class="lead-title">Welcome to The Naija Mirror</h2>
            <p class="standfirst">Our newsroom is preparing its first edition.</p>
        @endif
    </section>
    <aside class="briefing" aria-labelledby="briefing-title">
        <div class="kicker">01 / The briefing</div>
        <h2 id="briefing-title">Latest stories</h2>
        @forelse($latest->take(4) as $item)
            <article>
                <span class="kicker">{{ $item->category->name }}</span>
                <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
                <small>{{ $item->kind->label() }} · {{ $item->readingMinutes() }} min read</small>
            </article>
        @empty
            <p class="muted">No stories published yet.</p>
        @endforelse
        <a class="plain-link" href="{{ route('politics') }}">Explore Politics →</a>
    </aside>
</div>
@include('partials.placement')
@if($politicsLatest->isNotEmpty())
    <div class="section-heading"><h2><a href="{{ route('politics') }}">Politics</a></h2><span><a href="{{ route('politics.data') }}">Political database →</a></span></div>
    <div class="story-grid four">@foreach($politicsLatest as $item)@include('partials.card')@endforeach</div>
@endif
<div class="section-heading"><h2>Across the Mirror</h2><span>The latest</span></div>
<div class="story-grid">@foreach($latest as $item)@include('partials.card')@endforeach</div>
@endsection
