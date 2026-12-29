@extends('layouts.public')
@php($tz = config('site.display_timezone'))
@php($tzLabel = config('site.display_timezone_label'))
@php($published = $article->first_published_at ?? $article->publish_at)
@section('title', $article->titleWithSign($article->seo_title).' | '.config('app.name'))
@section('description', $article->seo_description ?: $article->excerpt)
@section('canonical', $article->url())
@section('robots', \App\Support\Robots::for(! $preview && $article->indexable, 'noindex,nofollow'))
@section('ogtype', 'article')
{{-- Kept for members: the headline, summary and picture are public, the rest is not sent to anyone else. --}}
@php($locked = ! $preview && ! \App\Support\Members::mayRead($article))
@php($shareImage = \App\Support\ShareImage::forArticle($article))
@section('social')
    @if($published)<meta property="article:published_time" content="{{ $published->toAtomString() }}">@endif
    @if($modified = $article->modifiedAt())<meta property="article:modified_time" content="{{ $modified->toAtomString() }}">@endif
    <meta property="article:section" content="{{ $article->category->name }}">
    @if($article->author && ! $article->isSponsored())<meta property="article:author" content="{{ $article->author->publicUrl() }}">@endif
    @foreach($article->tags as $tag)<meta property="article:tag" content="{{ $tag->name }}">@endforeach
    @if($article->isPodcast() && $article->audio && ! \App\Support\Members::locks($article))
        <meta property="og:audio" content="{{ $article->audio->url() }}">
        <meta property="og:audio:type" content="{{ $article->audio->mime }}">
    @endif
@endsection
@if($article->isPodcast())
@push('head')
    <link rel="alternate" type="application/rss+xml" title="{{ \App\Support\Podcast::title() }}" href="{{ route('podcast.feed') }}">
@endpush
@elseif(! $preview && ! (\App\Support\TransferMirror::covers($article->category) && ! \App\Support\TransferMirror::enabled()))
{{-- The story's section feed (Google Discover's Follow feature reads the feed a page names; register item ENG-08). --}}
@push('head')
    <link rel="alternate" type="application/rss+xml" title="{{ $article->category->name }} | {{ config('app.name') }}" href="{{ route('section.feed', $article->category->slug) }}">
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
    <div class="kicker"><span class="kind kind-{{ $article->kind->value }}">{{ $article->kind->label() }}</span> @if($article->isLive())<span class="live-badge">Live</span>@endif @if(isset(\App\Support\TransferMirror::FORMATS[$article->football_format]) && \App\Support\TransferMirror::enabled())<a href="{{ route('football.format', $article->football_format) }}">{{ \App\Support\TransferMirror::FORMATS[$article->football_format][0] }}</a>@endif</div>
    {{-- Text readers see about the story's sources and corrections never names a movement website's address or the page of
         a source shown unlinked; checked again here because a website can be marked as a movement's after the text was
         saved, and a correction is permanent (Services\Newsroom\ReaderText; round 8 of PR 62). --}}
    @php($readerText = \App\Services\Newsroom\ReaderText::forSources($article->sourceRecords))
    @php($retraction = $article->corrections->firstWhere('type', 'retraction'))
    @if($retraction)
        <div class="notice notice-strong" role="note" data-listen-part>
            <strong>Retracted</strong> on <time datetime="{{ $retraction->published_at->toAtomString() }}">{{ $retraction->published_at->setTimezone($tz)->format('j F Y') }}</time>. The central claims of this article can no longer be relied on.
            <span class="preserve">{{ $readerText->note($retraction->note) }}</span>
        </div>
    @endif
    <h1 data-listen-part>{{ $article->title }}</h1>
    <p class="standfirst" data-listen-part>{{ $article->excerpt }}</p>
    @if($commentsOpen)
        <a class="discussion-link" href="#comments">Reader discussion ↓</a>
    @endif
    <div class="byline">
        @if($article->isSponsored())
            {{-- Paid content: credited to the sponsor, never to a journalist (no byline link, no rel=author). --}}
            Paid for by <strong>{{ $article->sponsor }}</strong>
        @else
            @php($byline = $article->author->publicProfile())
            By <a href="{{ $byline->publicUrl() }}" rel="author">{{ $byline->name }}</a>@if($byline->job_title), {{ $byline->job_title }}@endif
        @endif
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
    <p class="kind-note"@if($article->kind !== \App\Enums\ArticleKind::News) data-listen-part @endif>{{ $article->kindNote() }}</p>
    @includeWhen($article->football_format !== null, 'partials.transfer-facts')
    {{-- The reader's own device reads the story aloud (assets/listen.js shows the button only where a voice is installed). --}}
    @if(! $locked && ! $article->audio && $article->kind !== \App\Enums\ArticleKind::Live && \App\Models\Setting::get('features.listen', true))
        <p class="listen" data-listen hidden><button type="button" data-listen-play><span data-state="play">Listen to this story</span><span data-state="pause" hidden>Pause</span><span data-state="resume" hidden>Continue</span></button><button type="button" data-listen-stop hidden>Stop</button></p>
        @push('head')<script src="{{ asset('assets/listen.js') }}?v={{ $assetVersion }}" defer></script>@endpush
    @endif
    {{-- One label per story (App\Support\Disclosure): paid, agency or partner copy, or a later staff edit of a newsroom
         story; none for staff reporting and opinion, whose byline and type note say it. No AI wording for readers (owner
         decision of 2026-12-13); every story ends with "Spotted an error?" and the complaints link. --}}
    @php($disclosure = \App\Support\Disclosure::for($article))
    @if($disclosure->text)
        <p class="notice{{ $disclosure->type === \App\Support\Disclosure::EDITED ? '' : ' notice-strong' }} disclosure disclosure-{{ $disclosure->type }}" role="note" data-listen-part data-disclosure="{{ $disclosure->type }}">{{ $disclosure->text }}</p>
    @endif
    @if($article->affiliate_links)
        <p class="notice" role="note" data-listen-part>This article contains affiliate links. If you buy something through them, The Naija Mirror may earn a commission. This does not influence our editorial decisions.</p>
    @endif

    {{-- Featured video (YouTube or TikTok): a click-to-load placeholder, nothing requested from the platform before Play. --}}
    @if($featuredVideo = $locked ? null : $article->featuredVideo())
        {!! $featuredVideo->placeholder($article->title, $article->leadMedia?->isPublic() ? (string) \App\Services\Content\Renderers\MediaImageRenderer::picture($article->leadMedia, '', $featuredVideo->isTikTok() ? '(min-width: 400px) 340px, 100vw' : '(min-width: 900px) 790px, 100vw', false) : null) !!}
    @elseif($photo = $article->photo())
        {{-- In football an upright photo of a player stands whole, no higher than the screen. --}}
        @php($photoText = \App\Support\PhotoCredit::caption($photo))
        <figure class="lead-figure{{ $photo->height > $photo->width && \App\Support\TransferMirror::covers($article->category) ? ' lead-upright lead-shape-'.\App\Support\PhotoFocus::shape($photo->width, $photo->height) : '' }}">
            {!! \App\Services\Content\Renderers\MediaImageRenderer::picture($photo, (string) $photo->alt, '(min-width: 900px) 790px, calc(100vw - 32px)', false, true) !!}
            @if($photoText !== '' || $photo->credit)
                <figcaption>{{ $photoText }} @if($photo->credit)<span class="credit">{{ \App\Support\PhotoCredit::credit($photo) }}</span>@endif</figcaption>
            @endif
        </figure>
    @elseif($article->hasPicture())
        {{-- Without a picture the text follows the headline at once. --}}
        <figure><img src="{{ $article->ownImageUrl() }}" width="800" height="480" alt="" fetchpriority="high"><figcaption>Illustration · The Naija Mirror</figcaption></figure>
    @endif

    @if($article->factCheck && $article->factCheck->isSignedOff())
        <section class="verdict verdict-{{ $article->factCheck->rating->value }}" aria-labelledby="verdict-title">
            <h2 id="verdict-title" data-listen-part>Our verdict: {{ $article->factCheck->rating->label() }}</h2>
            {{-- Never a movement website's address or link, nor the page of a source shown unlinked (ReaderText; follow-up
                 review of PR 62, item 1): checked when the verdict is saved and again here. --}}
            <p data-listen-part><strong>Claim:</strong> “{{ $readerText->note($article->factCheck->claim) }}” — {{ $readerText->note($article->factCheck->claimant) }}@if($article->factCheck->claim_date), {{ $article->factCheck->claim_date->format('j F Y') }}@endif
                @if($article->factCheck->claim_url)@if($readerText->mayLink($article->factCheck->claim_url)) (<a href="{{ $article->factCheck->claim_url }}" rel="noopener nofollow">where the claim was made</a>)@else<span class="claim-unlinked"> (the page where the claim was made is not linked)</span>@endif @endif</p>
            <p class="preserve" data-listen-part>{{ $readerText->note($article->factCheck->rating_explanation) }}</p>
        </section>
    @endif

    @if($locked)
        @include('partials.members-gate')
    @else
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
    @endif
    @include('partials.share')
    @unless($preview)@include('partials.google-favorites')@endunless

    @if($article->kind->value === 'live' && ! $locked)
        <section class="live-feed" aria-labelledby="live-title">
            <h2 id="live-title">{{ $article->isLive() ? 'Live updates' : 'Live coverage has ended' }}</h2>
            @forelse($article->liveUpdates as $update)
                <article class="live-update" id="update-{{ $update->id }}">
                    <p class="live-time"><time datetime="{{ $update->posted_at->toAtomString() }}">{{ $update->posted_at->setTimezone($tz)->format('H:i') }} {{ $tzLabel }}, {{ $update->posted_at->setTimezone($tz)->format('j M') }}</time>@if($update->pinned) · <strong>Pinned</strong>@endif</p>
                    {{-- An address readers may not see is cut from the headline; an update whose text names one, as written or as
                         drawn, is withheld, and any link left to such an address is plain text (ReaderText::liveUpdateHtml;
                         follow-up review of PR 62, item 2, P3 and N2). --}}
                    @if($update->headline)<h3>{{ $readerText->note($update->headline, \App\Services\Newsroom\ReaderText::WITHHELD_HEADLINE) }}</h3>@endif
                    <div class="article-body small">{!! $readerText->liveUpdateHtml($update->body) !!}</div>
                    <p class="muted">{{ $update->author->name }}</p>
                </article>
            @empty
                <p class="muted">Updates will appear here.</p>
            @endforelse
        </section>
    @endif

    @include('partials.hub-links', ['article' => $article])
    @if($article->tags->isNotEmpty())
        <nav class="topic-nav" aria-label="Topics in this article">@foreach($article->tags as $tag)<a href="{{ $tag->url() }}">{{ $tag->name }}</a>@endforeach</nav>
    @endif

    @if($article->sourceRecords->isNotEmpty() || $article->sources)
        <section class="source-box" aria-labelledby="sources-title">
            <h2 id="sources-title">Sources and references</h2>
            @if($article->sourceRecords->isNotEmpty())
                {{-- An entry repeated word for word is listed once (ArticleSource::distinctForReaders). Original statements and
                     records, reports by other outlets (type media) and other sources are listed under their own headings when a
                     story has more than one kind; with one kind the list is shown as before, without a heading. --}}
                @php($readerSources = \App\Models\ArticleSource::distinctForReaders($article->sourceRecords))
                @php($movementDomains = \App\Models\ArticleSource::movementDomainsIn($article->sourceRecords))
                @php($namedHosts = \App\Models\ArticleSource::claimHostsIn($article->sourceRecords))
                {{-- A title, publisher or "carried by" naming a movement website's address, or the page of a source shown
                     unlinked, is withheld (ArticleSource::readerText with ReaderText::terms()). --}}
                @php($readerAddresses = $readerText->terms())
                @php($sourceGroups = collect([
                    ['Original statements and records', $readerSources->filter->isPrimary()->values()],
                    ['Reports by other outlets', $readerSources->filter(fn ($s) => $s->source_type === 'media')->values()],
                    ['Other sources', $readerSources->filter(fn ($s) => ! $s->isPrimary() && $s->source_type !== 'media')->values()],
                ])->filter(fn ($group) => $group[1]->isNotEmpty())->values())
                @php($sourceGroups = $sourceGroups->count() > 1 ? $sourceGroups->all() : [[null, $readerSources]])
                @foreach($sourceGroups as [$groupTitle, $groupSources])
                @if($groupTitle)<h3 class="source-group">{{ $groupTitle }}</h3>@endif
                <ol class="sources">
                    @foreach($groupSources as $source)
                        @if($source->isShownUnlinked($article->sourceRecords, $movementDomains))
                            {{-- Shown as plain text, never a link and never its address: a movement's own statement or a page on a website
                                 a movement runs (owner decisions of 2026-12-12, MV-10). Enough to trace it (owner, 2026-12-13): who
                                 published it and where, the date, the title, why it is not linked and, when there is one, a checked
                                 public copy on another website (ArticleSource::publicCopyUrl, Services\Newsroom\PublicCopy). --}}
                            @php($shownTitle = $source->readerText('title', $readerAddresses))
                            <li class="source-unlinked">
                                {{ $source->unlinkedOrigin($article->sourceRecords, $namedHosts, $readerAddresses) }}@if($source->published_on), published {{ $source->published_on->format('j M Y') }}@endif: {{ $shownTitle !== null ? '“'.$shownTitle.'”' : 'title withheld' }} (not linked)
                                @if($source->isVerified())<span class="verified" title="Checked by our desk">Verified</span>@endif
                                @php($publicCopy = $source->publicCopyUrl($article->sourceRecords, $movementDomains))
                                @if($publicCopy)<span class="source-copy">Public copy: <a href="{{ $publicCopy }}" rel="noopener">{{ \App\Models\ArticleSource::shownHost($publicCopy) }}</a></span>@endif
                                {{-- The movement reason only where readers are told a movement is behind it (ArticleSource::unlinkedForMovement);
                                     a page kept unlinked by an older or newsroom mark, on an official or UN website say, gets a neutral line. --}}
                                @if($source->unlinkedForMovement($article->sourceRecords, $namedHosts))
                                <span class="source-note">Why it is not linked: we do not link to the websites or statements of separatist and autonomist movements. The details above are given so you can find it yourself.</span>
                                @else
                                <span class="source-note">Why it is not linked: we keep it unlinked as a precaution. The details above are given so you can find it yourself.</span>
                                @endif
                            </li>
                        @else
                        @php($shownTitle = $source->readerText('title', $readerAddresses) ?? 'Title withheld')
                        @php($shownPublisher = $source->readerText('publisher', $readerAddresses))
                        <li>
                            @if($source->url)<a href="{{ $source->url }}" rel="noopener">{{ $shownTitle }}</a>@else{{ $shownTitle }}@endif
                            @if($shownPublisher) — {{ $shownPublisher }}@endif
                            <span class="muted">({{ $source->kindLabel() }}@if($source->accessed_on), accessed {{ $source->accessed_on->format('j M Y') }}@endif)</span>
                            @if($source->isVerified())<span class="verified" title="Checked by our desk">Verified</span>@endif
                        </li>
                        @endif
                    @endforeach
                </ol>
                @endforeach
            @endif
            @if($article->sources)<p class="preserve">{{ $readerText->note($article->sources) }}</p>@endif
        </section>
    @endif

    @if($article->corrections->isNotEmpty())
        <section class="source-box corrections" aria-labelledby="corrections-title">
            <h2 id="corrections-title">Corrections and updates</h2>
            <ol class="timeline">
                @foreach($article->corrections as $correction)
                    <li><strong>{{ $correction->label() }}</strong> · <time datetime="{{ $correction->published_at->toAtomString() }}">{{ $correction->published_at->setTimezone($tz)->format('j F Y, H:i') }} {{ $tzLabel }}</time><p class="preserve">{{ $readerText->note($correction->note) }}</p></li>
                @endforeach
            </ol>
        </section>
    @endif
    <p class="muted">Spotted an error? See our <a href="{{ route('corrections') }}">corrections policy</a> or <a href="{{ route('contact', ['category' => 'corrections']) }}">report it to the newsroom</a>. For a formal complaint, <a href="{{ route('complaints', ['article' => $article->url()]) }}">use our complaints process</a>.</p>
</article>

@include('partials.placement', ['placement' => $placement ?? null, 'slot' => 'article-inline'])

@if($related->count())
    <div class="section-heading"><h2>Related reporting</h2></div>
    <div class="story-grid four" data-area="Related reporting">@foreach($related as $item)@include('partials.card')@endforeach</div>
@endif

@if($commentsOpen)
    @include('partials.comments')
@endif
@unless($preview)@include('partials.most-read')@endunless
@endsection
