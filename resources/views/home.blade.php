@extends('layouts.public')
@section('title', config('app.name').' · '.config('site.tagline'))
@section('canonical', route('home'))
@section('schema')<script type="application/ld+json">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>@endsection
@section('content')
<h1 class="sr">{{ config('app.name') }}: front page</h1>

@if($live->isNotEmpty())
    <section class="breaking" aria-labelledby="breaking-title" data-area="Home: Live">
        <h2 id="breaking-title" class="live-badge">Live</h2>
        <ul>
            @foreach($live as $item)
                <li><a href="{{ $item->url() }}">{{ $item->title }}</a></li>
            @endforeach
        </ul>
    </section>
@endif

@if($lead)
    {{-- Front page as blocks (owner's request of 2026-12-12): lead block, a row of four cards, a row of five headlines,
         then one block per section with the open editorial sections among them (HomePage rule 6), the numbered list; the
         newsletter band is in the layout. --}}
    @php($side = $briefing->take(\App\Services\HomePage::TOP_SIDE))
    @php($cards = $briefing->slice(\App\Services\HomePage::TOP_SIDE, \App\Services\HomePage::TOP_CARDS))
    @php($headlines = $briefing->slice(\App\Services\HomePage::TOP_SIDE + \App\Services\HomePage::TOP_CARDS, \App\Services\HomePage::TOP_HEADLINES))
    @if($headlines->isNotEmpty())
        <section class="news-block" aria-labelledby="headlines-title" data-area="Home: Headlines">
            <h2 class="brief-title" id="headlines-title">In brief</h2>
            <ul class="headline-row">
                @foreach($headlines as $item)
                    <li><h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>@include('partials.story-meta')</li>
                @endforeach
            </ul>
        </section>
    @endif
    <section class="news-block news-block-top" aria-label="Lead story" data-area="Home: Lead story">
        @include('partials.lead-block', ['lead' => $lead, 'side' => $side, 'level' => 2, 'eager' => true, 'sideId' => 'briefing-title', 'sideTitle' => 'Top stories', 'sideImages' => true, 'cover' => true, 'mediaSizes' => \App\Support\ImageSizes::HERO])
    </section>
    @if(count($sections) + count($editorial) >= 2)
        <nav class="edition-index" aria-label="On this front page" id="edition-index">
            <details>
                <summary>Jump to a section</summary>
                <ul>
                    @if($homeDesk->isNotEmpty())
                        <li><a href="#home-desk-title">Nigeria &amp; South East</a></li>
                    @endif
                    @foreach($sections as $position => $desk)
                        <li><a href="#block-{{ $desk['category']->slug }}">{{ $desk['category']->name }}</a></li>
                        @foreach($editorial as $feature)
                            @if($feature['after'] === $position)
                                <li><a href="#editorial-{{ $feature['slug'] }}">{{ $feature['title'] }}</a></li>
                            @endif
                        @endforeach
                    @endforeach
                    @foreach($editorial as $feature)
                        @if($feature['after'] === null)
                            <li><a href="#editorial-{{ $feature['slug'] }}">{{ $feature['title'] }}</a></li>
                        @endif
                    @endforeach
                    @if($trending->isNotEmpty() || $latest->isNotEmpty())
                        <li><a href="#ranked-title">{{ $trending->isNotEmpty() ? 'Most read' : 'Latest' }}</a></li>
                    @endif
                    @if($more->isNotEmpty())
                        <li><a href="#more-title">More from the Mirror</a></li>
                    @endif
                </ul>
            </details>
        </nav>
    @endif
    {{-- Nigeria & South East (App\Services\HomePage, rule 3): editors' picks, then the newest home stories. --}}
    @if($homeDesk->isNotEmpty())
        <section class="news-block home-desk" aria-labelledby="home-desk-title" data-area="Home: Nigeria and South East">
            <div class="block-head">
                <h2 class="block-label" id="home-desk-title"><a href="{{ route('country', 'nigeria') }}">Nigeria &amp; South East</a></h2>
                <a class="block-more" href="{{ route('country', 'nigeria') }}">More Nigeria →</a>
            </div>
            <div class="card-row">@foreach($homeDesk as $item)@include('partials.news-card', ['cardSizes' => \App\Support\ImageSizes::DESK])@endforeach</div>
        </section>
    @endif
    @if($cards->isNotEmpty())
        <section class="news-block" aria-labelledby="cards-title" data-area="Home: Top stories">
            <h2 class="sr" id="cards-title">More top stories</h2>
            <div class="card-row">@foreach($cards as $item)@include('partials.news-card')@endforeach</div>
        </section>
    @endif
    @include('partials.placement', ['slot' => 'home-leaderboard'])

    @include('partials.rooms-band')
    @include('partials.shop-shelf')
    @include('partials.member-panel')

    {{-- The first two sections get the wide layout, the rest the compact columns. --}}
    <div class="feature-desks">
    @foreach($sections as $i => $block)
        @php($blockArticles = $block['articles']->values())
        <section class="news-block" aria-labelledby="block-{{ $block['category']->slug }}" data-area="Home: {{ $block['category']->name }}">
            <div class="block-head">
                <h2 class="block-label" id="block-{{ $block['category']->slug }}"><a href="{{ $block['category']->url() }}">{{ $block['category']->name }}</a></h2>
                @if($block['category']->slug === 'politics')<a class="block-more" href="{{ route('politics.data') }}">Political database →</a>
                @else<a class="block-more" href="{{ $block['category']->url() }}">More {{ $block['category']->name }} →</a>@endif
            </div>
            @include('partials.lead-block', ['lead' => $blockArticles->first(), 'side' => $blockArticles->slice(1, 3), 'level' => 3, 'eager' => false, 'sideImages' => $i < 2])
            @if($blockArticles->count() > 4)
                <div class="card-row">@foreach($blockArticles->slice(4) as $item)@include('partials.news-card')@endforeach</div>
            @endif
        </section>
        @if($i === 1)</div><div class="desk-grid">@endif
        @if($i === 1)@include('partials.placement', ['placement' => $midPlacement, 'slot' => 'home-mid'])@endif
        {{-- Editorial sections (HomePage rule 6): after every second section block, the next open one with stories. --}}
        @foreach($editorial as $block)@if($block['after'] === $i)@include('partials.editorial-block')@endif @endforeach
    @endforeach
    @foreach($editorial as $block)@if($block['after'] === null)@include('partials.editorial-block')@endif @endforeach

    </div>

    {{-- "Most read" only from real human readership (article_views, bots subtracted, at least three stories);
         otherwise the newest stories not already shown above, numbered by time and labelled "Latest". --}}
    @php($ranked = $trending->isNotEmpty() ? $trending : $latest)
    @if($ranked->isNotEmpty())
        <section class="news-block ranked" aria-labelledby="ranked-title" data-area="{{ $trending->isNotEmpty() ? 'Home: Most read' : 'Home: Latest' }}">
            <div class="block-head">
                <h2 class="block-label" id="ranked-title">{{ $trending->isNotEmpty() ? 'Most read' : 'Latest' }}</h2>
                <span class="block-note">{{ $trending->isNotEmpty() ? 'This week, counted from reader visits' : 'More recent stories, newest first' }}</span>
            </div>
            <ol class="ranked-list" role="list">
                @foreach($ranked as $item)
                    <li><a href="{{ $item->url() }}">{{ $item->title }}</a></li>
                @endforeach
            </ol>
        </section>
    @endif

    @if($more->isNotEmpty())
        <section class="news-block" aria-labelledby="more-title" data-area="Home: More from the Mirror">
            <div class="block-head"><h2 class="block-label" id="more-title">More from the Mirror</h2></div>
            <div class="card-row">@foreach($more as $item)@include('partials.news-card')@endforeach</div>
        </section>
    @endif
    @if(count($sections) + count($editorial) >= 2)
        <a class="edition-return" href="#edition-index">Back to section index ↑</a>
    @endif
@else
    <section class="first-edition" aria-labelledby="first-edition-title">
        <p class="kicker">Welcome</p>
        <h2 id="first-edition-title">The Naija Mirror is getting ready to publish</h2>
        <p class="standfirst">Independent reporting, analysis and perspectives on Nigeria, Africa and the world. Our first reports will appear on this page as soon as they are published.</p>
        <ul class="first-edition-links">
            <li><a href="#newsletter">Get the Mirror briefing by email</a></li>
            <li><a href="{{ route('politics.data') }}">Explore the political database</a></li>
            <li><a href="{{ route('about') }}">About The Naija Mirror</a></li>
            <li><a href="{{ route('contact', ['category' => 'news_tip']) }}">Send us a news tip</a></li>
        </ul>
    </section>
    @include('partials.rooms-band')
    @include('partials.shop-shelf')
    @include('partials.member-panel')
@endif
@endsection
