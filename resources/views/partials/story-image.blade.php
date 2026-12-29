{{--
    A story's picture in a card or list (audit brief P1 item 9): its approved photo as <picture> with AVIF and WebP
    sources and a JPEG fallback in every derived width, so a phone downloads a small file; otherwise its older
    illustration (SVG). A story with neither prints nothing here: its card is a cover (Article::coverTone), unless $always
    is set (a video needs a picture to press on). The link is a duplicate of the headline link, so it is hidden from screen readers and the
    keyboard, and the picture has empty alt text (it adds nothing the headline does not say).
    Expects $item; optional $sizes (the slot's rendered width), $lazy (default true), $priority (the page's LCP image
    only), $maxWidth (widest file offered, default 800: a card is at most about 360 px wide, so 800 is sharp even on
    a 3x phone screen), $class (on the link) and $square (the football pages: square boxes). The picture of a football story has the
    classes of its box on the link, on every page (Article::pictureBox).
--}}
@php($photo = ($always ?? false) && $item->leadMedia?->isPublic() ? $item->leadMedia : $item->photo())
@php($src = $photo ? null : (($always ?? false) ? $item->imageUrl(800) : ($item->hasPicture() ? $item->ownImageUrl(800) : null)))
@php($box = $photo ? $item->pictureBox() : null)
@php($linkClass = trim(($class ?? '').' '.$box.($box !== null && ($square ?? false) ? ' tm-square' : '')))
@php($wideInSquare = $box !== null && ($square ?? false) && str_contains($box, 'tm-wide'))
@if($box !== null)@include('partials.transfer-css')@endif
@if($photo || $src)
    <a href="{{ $item->url() }}" tabindex="-1" aria-hidden="true" @if($linkClass !== '') class="{{ $linkClass }}" @endif>
        @if($photo){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($photo, '', $wideInSquare ? \App\Support\ImageSizes::CARD_WIDE_IN_SQUARE : ($sizes ?? \App\Support\ImageSizes::CARD), $lazy ?? true, $priority ?? false, $wideInSquare ? 1200 : ($maxWidth ?? 800)) !!}
        @else<img src="{{ $src }}" width="800" height="480" alt="" decoding="async" @if($lazy ?? true) loading="lazy" @elseif($priority ?? false) fetchpriority="high" @endif>@endif
    </a>
@endif
