{{-- Advert slot. A running campaign's advert when one fits this place and page (AdServer: contextual only, caps
     respected), otherwise the house placement set in "Ad placements". Always labelled; no third-party code. --}}
@php
    $adSlot = $slot ?? null;
    $adContext = ['categories' => [], 'tags' => []];
    if (isset($article) && $article instanceof \App\Models\Article) {
        $adContext['categories'] = array_values(array_filter([(int) $article->category_id, (int) $article->category?->parent_id]));
        $adContext['tags'] = $article->relationLoaded('tags') ? $article->tags->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
    } elseif (isset($category) && $category instanceof \App\Models\Category) {
        $adContext['categories'] = array_values(array_filter([(int) $category->id, (int) $category->parent_id]));
    }
    // Members read without adverts.
    $forMember = \App\Support\Members::current() !== null;
    $ad = $adSlot && ! $forMember ? app(\App\Services\Ads\AdServer::class)->pick($adSlot, $adContext) : null;
@endphp
@if($ad)
<aside class="placement placement-{{ $ad['size'] }}" aria-label="Advertisement" data-ad="{{ $ad['creative_id'] }}" data-ad-slot="{{ $ad['slot'] }}" data-ad-token="{{ $ad['token'] }}">
    <span class="placement-label">Advertisement · {{ $ad['advertiser'] }}</span>
    <a href="{{ $ad['click'] }}" rel="sponsored noopener" target="_blank">
        <img src="{{ $ad['image'] }}" width="{{ $ad['width'] }}" height="{{ $ad['height'] }}" alt="{{ $ad['alt'] }}" loading="lazy" decoding="async">
    </a>
</aside>
@elseif(! $forMember && !empty($placement) && \App\Models\Media::forSaleOnly($placement->media)?->isPublic() && $placement->link_url)
<aside class="placement" aria-label="Advertisement">
    <span class="placement-label">Advertisement · {{ $placement->sponsor }}</span>
    <a href="{{ $placement->link_url }}" rel="sponsored noopener" target="_blank">
        <img src="{{ $placement->media->url(1200) }}" width="{{ min(1200, $placement->media->width) }}" height="{{ $placement->media->heightFor(min(1200, $placement->media->width)) }}" alt="{{ $placement->media->alt }}" loading="lazy" decoding="async">
    </a>
</aside>
@endif
