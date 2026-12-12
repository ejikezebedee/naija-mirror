@extends('layouts.public')
@php($tz = config('site.display_timezone'))
@php($tzLabel = config('site.display_timezone_label'))
@php($published = $article->first_published_at ?? $article->publish_at)
@section('title', ($article->seo_title ?: $article->title).' | '.config('app.name'))
@section('description', $article->seo_description ?: $article->excerpt)
@section('canonical', $article->url())
@section('robots', $preview || ! $article->indexable || ! config('site.indexable') ? 'noindex,nofollow' : 'index,follow,max-image-preview:large,max-snippet:-1')
@section('ogtype', 'article')
@php($shareImage = \App\Support\ShareImage::forArticle($article))
@section('social')
    @if($published)<meta property="article:published_time" content="{{ $published->toAtomString() }}">@endif
    @if($article->content_updated_at)<meta property="article:modified_time" content="{{ $article->content_updated_at->toAtomString() }}">@endif
    <meta property="article:section" content="{{ $article->category->name }}">
    @if($article->author)<meta property="article:author" content="{{ $article->author->publicUrl() }}">@endif
    @foreach($article->tags as $tag)<meta property="article:tag" content="{{ $tag->name }}">@endforeach
    @if($article->isPodcast() && $article->audio)
        <meta property="og:audio" content="{{ $article->audio->url() }}">
        <meta property="og:audio:type" content="{{ $article->audio->mime }}">
    @endif
@endsection
@if($article->isPodcast())
@push('head')
    <link rel="alternate" type="application/rss+xml" title="{{ \App\Support\Podcast::title() }}" href="{{ route('podcast.feed') }}">
@endpush
@endif
@section('schema')@if($schema)<script type="application/ld+json">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>@endif @endsection
@section('content')
@if($preview)<div class="notice notice-strong" role="note">{{ $preview }}</div>@endif
<article class="article-page" id="article">
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="{{ route('home') }}">Home</a> /
        @if($article->category->parent)<a href="{{ $article->category->parent->url() }}">{{ $article->category->parent->name }}</a> / @endif
        <a href="{{ $article->category->url() }}">{{ $article->category->name }}</a>
    </nav>
    <div class="kicker"><span class="kind kind-{{ $article->kind->value }}">{{ $article->kind->label() }}</span> @if($article->isLive())<span class="live-badge">Live</span>@endif</div>
    @php($retraction = $article->corrections->firstWhere('type', 'retraction'))
    @if($retraction)
        <div class="notice notice-strong" role="note">
            <strong>Retracted</strong> on <time datetime="{{ $retraction->published_at->toAtomString() }}">{{ $retraction->published_at->setTimezone($tz)->format('j F Y') }}</time>. The central claims of this article can no longer be relied on.
            <span class="preserve">{{ $retraction->note }}</span>
        </div>
    @endif
    <h1>{{ $article->title }}</h1>
    <p class="standfirst">{{ $article->excerpt }}</p>
    <div class="byline">
        By <a href="{{ $article->author->publicUrl() }}" rel="author">{{ $article->author->name }}</a>@if($article->author->job_title), {{ $article->author->job_title }}@endif
        @if($published)
            · <time datetime="{{ $published->toAtomString() }}">{{ $published->setTimezone($tz)->format('j F Y, H:i') }} {{ $tzLabel }}</time>
        @else
            · Unpublished
        @endif
        @if($article->content_updated_at && $published && $article->content_updated_at->gt($published->copy()->addMinutes(10)))
            · Updated <time datetime="{{ $article->content_updated_at->toAtomString() }}">{{ $article->content_updated_at->setTimezone($tz)->format('j F Y, H:i') }} {{ $tzLabel }}</time>
        @endif
        · {{ $article->isPodcast() && $article->audio ? $article->audio->durationLabel().' listen' : $article->readingMinutes().' min read' }}
    </div>
    <p class="kind-note">{{ $article->kindNote() }}</p>
    @if($article->kind === \App\Enums\ArticleKind::Sponsored)
        <p class="notice notice-strong" role="note">@if($article->sponsor)Sponsored content, paid for by <strong>{{ $article->sponsor }}</strong>.@else Sponsored content.@endif Our journalists were not involved in producing it.</p>
    @endif
    @if($article->ai_generated)
        @php($aiSources = $article->sourceRecords->isNotEmpty() || $article->sources)
        <p class="notice notice-strong" role="note">@if($article->passedNewsroomGates())This story was written by AI from the sources listed below and checked automatically.@else This story was written with the help of AI{{ $aiSources ? ', from the sources listed below' : '' }}.@endif @if($article->editedByStaff()) It was later edited by our staff.@endif Spotted an error? <a href="{{ route('complaints') }}">Tell us</a>.</p>
    @endif
    @if($article->affiliate_links)
        <p class="notice" role="note">This article contains affiliate links. If you buy something through them, The Naija Mirror may earn a commission. This does not influence our editorial decisions.</p>
    @endif

    @if($article->videoId())
        {!! \App\Support\YouTube::placeholder($article->videoId(), $article->title, $article->leadMedia?->isPublic() ? (string) \App\Services\Content\Renderers\MediaImageRenderer::picture($article->leadMedia, '', '(min-width: 900px) 790px, 100vw', false) : null) !!}
    @elseif($article->leadMedia?->isPublic())
        <figure class="lead-figure">
            {!! \App\Services\Content\Renderers\MediaImageRenderer::picture($article->leadMedia, (string) $article->leadMedia->alt, '(min-width: 900px) 790px, 100vw', false) !!}
            @if($article->leadMedia->caption || $article->leadMedia->credit)
                <figcaption>{{ $article->leadMedia->caption }} @if($article->leadMedia->credit)<span class="credit">{{ $article->leadMedia->credit }}</span>@endif</figcaption>
            @endif
        </figure>
    @elseif($article->imageUrl())
        <figure><img src="{{ $article->imageUrl() }}" width="800" height="480" alt="" fetchpriority="high"><figcaption>{{ $article->usesBrandCard() ? $article->category->name.' · no photograph is available for this story' : 'Illustration · The Naija Mirror' }}</figcaption></figure>
    @endif

    @if($article->factCheck && $article->factCheck->isSignedOff())
        <section class="verdict verdict-{{ $article->factCheck->rating->value }}" aria-labelledby="verdict-title">
            <h2 id="verdict-title">Our verdict: {{ $article->factCheck->rating->label() }}</h2>
            <p><strong>Claim:</strong> “{{ $article->factCheck->claim }}” — {{ $article->factCheck->claimant }}@if($article->factCheck->claim_date), {{ $article->factCheck->claim_date->format('j F Y') }}@endif
                @if($article->factCheck->claim_url) (<a href="{{ $article->factCheck->claim_url }}" rel="noopener nofollow">where the claim was made</a>)@endif</p>
            <p class="preserve">{{ $article->factCheck->rating_explanation }}</p>
        </section>
    @endif

    @if($article->isPodcast())
        @if($article->audio)
            <section class="podcast-player" aria-labelledby="listen-title">
                @include('partials.episode-meta', ['episode' => $article])
                <h2 id="listen-title">Listen to this episode</h2>
                <audio controls preload="metadata">
                    <source src="{{ $article->audio->url() }}" type="{{ $article->audio->mime }}">
                    <a href="{{ $article->audio->url() }}">Download the episode</a>
                </audio>
                <p class="muted">Length {{ $article->audio->durationLabel() }}@if($article->explicit) · <span class="pill">Explicit</span>@endif
                    · <a href="{{ $article->audio->url() }}" download>Download ({{ $article->audio->formatLabel() }}, {{ $article->audio->sizeLabel() }})</a>
                    · <a href="{{ route('podcast') }}">All episodes</a>
                    · <a href="{{ route('podcast.feed') }}">Podcast feed (RSS)</a></p>
            </section>
        @elseif($preview)
            <p class="notice notice-strong" role="note">No audio file is attached to this episode yet. It cannot be published without one.</p>
        @endif
        <h2 class="show-notes-title">Show notes</h2>
    @endif
    <div class="article-body" data-article-body>{!! $bodyHtml !!}</div>
    @include('partials.share')

    @if($article->kind->value === 'live')
        <section class="live-feed" aria-labelledby="live-title">
            <h2 id="live-title">{{ $article->isLive() ? 'Live updates' : 'Live coverage has ended' }}</h2>
            @forelse($article->liveUpdates as $update)
                <article class="live-update" id="update-{{ $update->id }}">
                    <p class="live-time"><time datetime="{{ $update->posted_at->toAtomString() }}">{{ $update->posted_at->setTimezone($tz)->format('H:i') }} {{ $tzLabel }}, {{ $update->posted_at->setTimezone($tz)->format('j M') }}</time>@if($update->pinned) · <strong>Pinned</strong>@endif</p>
                    @if($update->headline)<h3>{{ $update->headline }}</h3>@endif
                    <div class="article-body small">{!! app(\App\Services\Content\ContentRenderer::class)->render($update->body) !!}</div>
                    <p class="muted">{{ $update->author->name }}</p>
                </article>
            @empty
                <p class="muted">Updates will appear here.</p>
            @endforelse
        </section>
    @endif

    @if($article->tags->isNotEmpty())
        <nav class="topic-nav" aria-label="Topics in this article">@foreach($article->tags as $tag)<a href="{{ $tag->url() }}">{{ $tag->name }}</a>@endforeach</nav>
    @endif

    @if($article->sourceRecords->isNotEmpty() || $article->sources)
        <section class="source-box" aria-labelledby="sources-title">
            <h2 id="sources-title">Sources and references</h2>
            @if($article->sourceRecords->isNotEmpty())
                <ol class="sources">
                    @foreach($article->sourceRecords as $source)
                        @if($source->isMovementStatement())
                            {{-- A movement's own statement: plain text, never a link, and never its address (owner decision of 2026-12-12). --}}
                            <li>
                                Statement by {{ $source->publisher ?: 'a movement' }} (not linked)@if($source->published_on), {{ $source->published_on->format('j M Y') }}@endif: {{ $source->title }}
                                @if($source->isVerified())<span class="verified" title="Checked by our desk">Verified</span>@endif
                            </li>
                        @elseif($source->isShownUnlinked($article->sourceRecords))
                            {{-- On a website run by a movement: plain text, never a link (review round 1, finding 1). --}}
                            <li>
                                {{ $source->title }}@if($source->publisher) — {{ $source->publisher }}@endif (not linked)
                                @if($source->isVerified())<span class="verified" title="Checked by our desk">Verified</span>@endif
                            </li>
                        @else
                        <li>
                            @if($source->url)<a href="{{ $source->url }}" rel="noopener">{{ $source->title }}</a>@else{{ $source->title }}@endif
                            @if($source->publisher) — {{ $source->publisher }}@endif
                            <span class="muted">({{ \App\Models\ArticleSource::TYPES[$source->source_type] ?? 'Source' }}@if($source->accessed_on), accessed {{ $source->accessed_on->format('j M Y') }}@endif)</span>
                            @if($source->isVerified())<span class="verified" title="Checked by our desk">Verified</span>@endif
                        </li>
                        @endif
                    @endforeach
                </ol>
            @endif
            @if($article->sources)<p class="preserve">{{ $article->sources }}</p>@endif
        </section>
    @endif

    @if($article->corrections->isNotEmpty())
        <section class="source-box corrections" aria-labelledby="corrections-title">
            <h2 id="corrections-title">Corrections and updates</h2>
            <ol class="timeline">
                @foreach($article->corrections as $correction)
                    <li><strong>{{ $correction->label() }}</strong> · <time datetime="{{ $correction->published_at->toAtomString() }}">{{ $correction->published_at->setTimezone($tz)->format('j F Y, H:i') }} {{ $tzLabel }}</time><p class="preserve">{{ $correction->note }}</p></li>
                @endforeach
            </ol>
        </section>
    @endif
    <p class="muted">Spotted an error? See our <a href="{{ route('corrections') }}">corrections policy</a> or <a href="{{ route('contact', ['category' => 'corrections']) }}">report it to the newsroom</a>. For a formal complaint, <a href="{{ route('complaints', ['article' => $article->url()]) }}">use our complaints process</a>.</p>
</article>

@include('partials.placement', ['placement' => $placement ?? null, 'slot' => 'article-inline'])

@if($commentsOpen)
    <section class="comments wrap-narrow" aria-labelledby="comments-title">
        <h2 id="comments-title">Reader comments</h2>
        @forelse($comments as $comment)
            <article class="comment"><p class="muted"><strong>{{ $comment->display_name }}</strong> · {{ $comment->created_at->setTimezone($tz)->format('j M Y, H:i') }}</p><p class="preserve">{{ $comment->body }}</p></article>
        @empty
            <p class="muted">No comments yet.</p>
        @endforelse
        @if(session('comment'))<p role="status" class="notice">{{ session('comment') }}</p>@endif
        @if($errors->comment->any())<div role="alert" class="error"><ul>@foreach($errors->comment->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <form method="post" action="{{ route('comments.store', $article->slug) }}" class="comment-form">
            @csrf
            <label>Display name (shown publicly; do not use your full name if you prefer not to)<input name="display_name" maxlength="60" required value="{{ old('display_name') }}"></label>
            <label>Comment<textarea name="body" rows="5" maxlength="2000" required>{{ old('body') }}</textarea></label>
            <div class="hp" aria-hidden="true"><label>Leave empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
            <label class="check"><input type="checkbox" name="guidelines" value="1" required> I will be respectful and not share personal information. Comments are reviewed before publication.</label>
            <button class="primary">Submit for review</button>
        </form>
    </section>
@endif

@if($related->count())
    <div class="section-heading"><h2>Related reporting</h2></div>
    <div class="story-grid four" data-area="Related reporting">@foreach($related as $item)@include('partials.card')@endforeach</div>
@endif
@endsection
