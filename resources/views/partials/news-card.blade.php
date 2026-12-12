{{-- A front-page / section card: image, headline, summary, meta line. Images load lazily and keep their space (5:3). --}}
<article class="news-card">
    @if($image = $item->imageUrl(800))
        <a href="{{ $item->url() }}" tabindex="-1" aria-hidden="true" class="news-card-media"><img width="800" height="480" loading="lazy" decoding="async" src="{{ $image }}" alt=""></a>
    @endif
    <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
    @if($item->excerpt)<p>{{ $item->excerpt }}</p>@endif
    @include('partials.story-meta')
</article>
