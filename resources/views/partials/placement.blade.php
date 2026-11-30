{{-- First-party placement. Clearly labelled; no third-party script or tracking. --}}
@if(!empty($placement) && $placement->media && $placement->media->isPublic() && $placement->link_url)
<aside class="placement" aria-label="Advertisement">
    <span class="placement-label">Advertisement · {{ $placement->sponsor }}</span>
    <a href="{{ $placement->link_url }}" rel="sponsored noopener" target="_blank">
        <img src="{{ $placement->media->url(1200) }}" width="{{ min(1200, $placement->media->width) }}" height="{{ $placement->media->heightFor(min(1200, $placement->media->width)) }}" alt="{{ $placement->media->alt }}" loading="lazy" decoding="async">
    </a>
</aside>
@endif
