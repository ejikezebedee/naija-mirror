{{--
    Lead block (owner's request of 2026-12-12): the lead story's headline and summary, its big image, and up to three
    stories stacked beside it (an image on the first only). On phones it stacks with the image first.
    Expects $lead, $side (collection), $level (heading level of the lead: 2 or 3), $eager (true only for the first
    block on the page), and optionally $sideTitle / $sideId (a hidden heading for the side list).
--}}
@php($hl = (int) ($level ?? 2))
@php($media = $lead->leadMedia?->isPublic() ? $lead->leadMedia : null)
@php($fallback = $media ? null : $lead->imageUrl(1200))
@php($hasMedia = $media || $fallback)
<div class="lead-block{{ $hasMedia ? '' : ' no-media' }}{{ $side->isEmpty() ? ' no-side' : '' }}">
    <div class="lb-text">
        <h{{ $hl }} class="lead-title"><a href="{{ $lead->url() }}">{{ $lead->title }}</a></h{{ $hl }}>
        @if($lead->excerpt)<p class="standfirst">{{ $lead->excerpt }}</p>@endif
        @include('partials.story-meta', ['item' => $lead])
    </div>
    @if($hasMedia)
        <div class="lb-media">
            <a href="{{ $lead->url() }}" tabindex="-1" aria-hidden="true">
                @if($media){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($media, '', '(min-width: 1000px) 640px, 100vw', ! ($eager ?? false)) !!}
                @else<img src="{{ $fallback }}" width="1200" height="720" alt="" decoding="async" @if($eager ?? false) fetchpriority="high" @else loading="lazy" @endif>@endif
            </a>
        </div>
    @endif
    @if($side->isNotEmpty())
        <div class="lb-side" @isset($sideId) role="region" aria-labelledby="{{ $sideId }}" @endisset>
            @isset($sideId)<h2 class="sr" id="{{ $sideId }}">{{ $sideTitle }}</h2>@endisset
            @foreach($side as $item)
                <article class="lb-side-story">
                    @if($loop->first && ($image = $item->imageUrl(800)))
                        <a href="{{ $item->url() }}" tabindex="-1" aria-hidden="true" class="news-card-media"><img width="800" height="480" @unless($eager ?? false) loading="lazy" @endunless decoding="async" src="{{ $image }}" alt=""></a>
                    @endif
                    <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
                    @include('partials.story-meta')
                </article>
            @endforeach
        </div>
    @endif
</div>
