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
    <div class="section-heading"><span class="kicker">The front page</span><span>Reporting · Analysis · Perspectives</span></div>
    <div class="lead-grid">
        <section class="lead" aria-label="Lead story" data-area="Home: Lead story">
            <div class="kicker">{{ $lead->category->name }} <span class="kind kind-{{ $lead->kind->value }}">{{ $lead->kind->label() }}</span></div>
            <h2 class="lead-title"><a href="{{ $lead->url() }}">{{ $lead->title }}</a></h2>
            <p class="standfirst">{{ $lead->excerpt }}</p>
            @if($lead->leadMedia?->isPublic())
                <a href="{{ $lead->url() }}" tabindex="-1" aria-hidden="true">{!! \App\Services\Content\Renderers\MediaImageRenderer::picture($lead->leadMedia, '', '(min-width: 1000px) 860px, 100vw', false) !!}</a>
            @elseif($lead->imageUrl())
                <a href="{{ $lead->url() }}" tabindex="-1" aria-hidden="true"><img class="hero-image" src="{{ $lead->imageUrl() }}" width="800" height="480" alt="" fetchpriority="high"></a>
            @endif
            <p class="byline">By {{ $lead->author->name }} · <time datetime="{{ $lead->publish_at->toAtomString() }}">{{ $lead->publish_at->setTimezone(config('site.display_timezone'))->format('j M Y, H:i') }}</time> · {{ $lead->readingMinutes() }} min read</p>
        </section>
        <aside class="briefing" aria-labelledby="briefing-title" data-area="Home: Latest news">
            <div class="kicker">The briefing</div>
            <h2 id="briefing-title">Latest news</h2>
            @forelse($briefing as $item)
                <article>
                    <span class="kicker">{{ $item->category->name }}</span>
                    <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
                    <small><time datetime="{{ $item->publish_at->toAtomString() }}">{{ $item->publish_at->setTimezone(config('site.display_timezone'))->format('j M, H:i') }}</time> · {{ $item->kind->label() }}</small>
                </article>
            @empty
                <p class="muted">More stories will appear here as they are published.</p>
            @endforelse
            @if($trending->isNotEmpty())
                <section class="trending" aria-labelledby="trending-title" data-area="Home: Most read">
                    <h2 id="trending-title" class="kicker">Most read this week</h2>
                    <ol>
                        @foreach($trending as $item)
                            <li><a href="{{ $item->url() }}">{{ $item->title }}</a></li>
                        @endforeach
                    </ol>
                </section>
            @endif
        </aside>
    </div>
    @include('partials.placement', ['slot' => 'home-leaderboard'])

    @if($featured->isNotEmpty())
        <div class="section-heading"><h2>Featured</h2><span>Chosen by our editors</span></div>
        <div class="story-grid" data-area="Home: Featured">@foreach($featured as $item)@include('partials.card')@endforeach</div>
    @endif

    @include('partials.podcast-strip')

    @foreach($sections as $i => $block)
        <div class="section-heading" data-area="Home: {{ $block['category']->name }}">
            <h2><a href="{{ $block['category']->url() }}">{{ $block['category']->name }}</a></h2>
            <span>
                @if($block['category']->slug === 'politics')<a href="{{ route('politics.data') }}">Political database →</a>
                @else<a href="{{ $block['category']->url() }}">More {{ $block['category']->name }} →</a>@endif
            </span>
        </div>
        <div class="story-grid four" data-area="Home: {{ $block['category']->name }}">@foreach($block['articles'] as $item)@include('partials.card')@endforeach</div>
        @if($i === 1)@include('partials.placement', ['placement' => $midPlacement, 'slot' => 'home-mid'])@endif
    @endforeach

    @if($more->isNotEmpty())
        <div class="section-heading"><h2>More from the Mirror</h2><span>The latest</span></div>
        <div class="story-grid" data-area="Home: More from the Mirror">@foreach($more as $item)@include('partials.card')@endforeach</div>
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
    @include('partials.podcast-strip')
@endif
@endsection
