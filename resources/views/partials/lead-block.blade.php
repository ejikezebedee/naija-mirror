{{--
    Lead block (owner's request of 2026-12-12): the lead story's headline and summary, its big image, and up to three
    stories stacked beside it (an image on the first only). On phones it stacks with the image first.
    Expects $lead, $side (collection), $level (heading level of the lead: 2 or 3), $eager (true only for the first
    block on the page), and optionally $sideTitle / $sideId (a hidden heading for the side list), $mediaSizes (the lead
    picture's rendered width) and $sideImages (a picture on every side story, not only the first) and
    $cover (the front page's full-width cover story: without a photo it is a headline panel, not a huge section card).
    Images (audit brief P1 item 9): only the first block's lead picture loads at once, with high priority (it is the
    page's largest first-screen image); every other picture loads lazily, the side story's too (below the first
    screen on phones). Our own drawn cover (words from edge to edge) is never cropped or covered: drawn-cover puts the
    headline panel beside it. A long headline gets a smaller size (lead-title-long) so it does not run to seven lines.
--}}
@php($hl = (int) ($level ?? 2))
@php($media = $lead->leadMedia?->isPublic() ? $lead->leadMedia : null)
@php($fallback = $media || (($cover ?? false) && $lead->usesBrandCard()) ? null : $lead->imageUrl(1200))
@php($hasMedia = $media || $fallback)
@php($eager = (bool) ($eager ?? false))
@php($drawn = $media && \App\Services\Newsroom\DrawnCovers::isOurs($media))
<div class="lead-block{{ $drawn ? ' drawn-cover' : '' }}{{ $hasMedia ? '' : ' no-media' }}{{ $side->isEmpty() ? ' no-side' : '' }}">
    <div class="lb-text">
        <h{{ $hl }} class="lead-title{{ mb_strlen($lead->title) > 90 ? ' lead-title-long' : '' }}"><a href="{{ $lead->url() }}">{{ $lead->title }}</a></h{{ $hl }}>
        @if($lead->excerpt)<p class="standfirst">{{ $lead->excerpt }}</p>@endif
        @include('partials.story-meta', ['item' => $lead])
    </div>
    @if($hasMedia)
        <div class="lb-media">
            <a href="{{ $lead->url() }}" tabindex="-1" aria-hidden="true">
                @if($media){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($media, '', $mediaSizes ?? \App\Support\ImageSizes::LEAD, ! $eager, $eager) !!}
                @else<img src="{{ $fallback }}" width="1200" height="720" alt="" decoding="async" @if($eager) fetchpriority="high" @else loading="lazy" @endif>@endif
            </a>
        </div>
    @endif
    @if($side->isNotEmpty())
        <div class="lb-side" @isset($sideId) role="region" aria-labelledby="{{ $sideId }}" @endisset>
            @isset($sideId)<h2 class="sr" id="{{ $sideId }}">{{ $sideTitle }}</h2>@endisset
            @foreach($side as $item)
                <article class="lb-side-story">
                    @if($loop->first || ($sideImages ?? false))@include('partials.story-image', ['class' => 'news-card-media', 'sizes' => \App\Support\ImageSizes::SIDE, 'lazy' => true, 'priority' => false])@endif
                    <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
                    @include('partials.story-meta')
                </article>
            @endforeach
        </div>
    @endif
</div>
