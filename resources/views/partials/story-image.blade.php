{{--
    A story's picture in a card or list (audit brief P1 item 9): its approved photo as <picture> with AVIF and WebP
    sources and a JPEG fallback in every derived width, so a phone downloads a small file; otherwise the section card or
    illustration (SVG). The link is a duplicate of the headline link, so it is hidden from screen readers and the
    keyboard, and the picture has empty alt text (it adds nothing the headline does not say).
    Expects $item; optional $sizes (the slot's rendered width), $lazy (default true), $priority (the page's LCP image
    only) and $class (on the link).
--}}
@php($photo = $item->leadMedia?->isPublic() ? $item->leadMedia : null)
@php($src = $photo ? null : $item->imageUrl(800))
@if($photo || $src)
    <a href="{{ $item->url() }}" tabindex="-1" aria-hidden="true" @isset($class) class="{{ $class }}" @endisset>
        @if($photo){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($photo, '', $sizes ?? \App\Support\ImageSizes::CARD, $lazy ?? true, $priority ?? false) !!}
        @else<img src="{{ $src }}" width="800" height="480" alt="" decoding="async" @if($lazy ?? true) loading="lazy" @elseif($priority ?? false) fetchpriority="high" @endif>@endif
    </a>
@endif
