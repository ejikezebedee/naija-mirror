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
                <li><a href="{{ $item->url() }}">{{ $item->title }}</a> @include('partials.transfer-sign', ['status' => $item->transferSign()])</li>
            @endforeach
        </ul>
    </section>
@endif

@if($lead)
    {{-- A short front page (owner's request of 2026-12-25): the running headlines, the lead with three stories, the
         Nigeria & South East row, one small box for each section and the numbered list; the newsletter band is in the layout. --}}
    @php($side = $briefing->take(\App\Services\HomePage::TOP_SIDE))
    @php($cards = $briefing->slice(\App\Services\HomePage::TOP_SIDE))
    @includeWhen($headlines->isNotEmpty(), 'partials.headline-ticker')
    <section class="news-block news-block-top" aria-label="Lead story" data-area="Home: Lead story">
        @include('partials.lead-block', ['lead' => $lead, 'side' => $side, 'level' => 2, 'eager' => true, 'sideId' => 'briefing-title', 'sideTitle' => 'Top stories', 'sideImages' => true, 'mediaSizes' => \App\Support\ImageSizes::HERO])
    </section>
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
    @include('partials.storytellers-strip')
    @include('partials.member-panel')

    @if($sections !== [])
        <div class="section-boxes">
            @foreach($sections as $block)
                @include('partials.section-box', ['id' => 'block-'.$block['category']->slug, 'title' => $block['category']->name, 'url' => $block['category']->url(), 'articles' => $block['articles']])
            @endforeach
        </div>
    @endif
    @include('partials.placement', ['placement' => $midPlacement, 'slot' => 'home-mid'])
    @if($editorial !== [])
        <div class="section-boxes section-boxes-text">
            @foreach($editorial as $block)
                @include('partials.section-box', ['id' => 'editorial-'.$block['slug'], 'title' => $block['title'], 'url' => $block['url'], 'articles' => $block['articles'], 'text' => true])
            @endforeach
        </div>
    @endif

    {{-- "Most read" only from real human readership (article_views, bots subtracted, at least three stories);
         otherwise the newest stories not already shown above, numbered by time and labelled "Latest". --}}
    @php($ranked = $trending->isNotEmpty() ? $trending : $latest)
    @if($ranked->isNotEmpty())
        <section class="news-block ranked" aria-labelledby="ranked-title" data-area="{{ $trending->isNotEmpty() ? 'Home: Most read' : 'Home: Latest' }}">
            <div class="block-head">
                <h2 class="block-label" id="ranked-title">{{ $trending->isNotEmpty() ? 'Most read' : 'Latest' }}</h2>
                <span class="block-note">@if($trending->isNotEmpty())This week, counted from reader visits @else <a href="{{ route('latest') }}">All latest news</a>@endif</span>
            </div>
            <ol class="ranked-list" role="list">
                @foreach($ranked as $item)
                    <li><a href="{{ $item->url() }}">{{ $item->title }}</a> @include('partials.story-labels')</li>
                @endforeach
            </ol>
        </section>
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
    @include('partials.storytellers-strip')
    @include('partials.member-panel')
@endif
@endsection
