{{-- A front-page / section card: image, headline, summary, meta line. Images load lazily and keep their space (5:3).
     Without a picture the headline itself is the cover, in the colour of its section. --}}
<article class="news-card{{ $item->hasPicture() ? '' : ' is-cover tone-'.$item->coverTone() }}">
    @include('partials.story-image', ['class' => 'news-card-media', 'sizes' => $cardSizes ?? \App\Support\ImageSizes::CARD])
    <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
    @if($item->excerpt)<p>{{ $item->excerpt }}</p>@endif
    @include('partials.story-meta')
</article>
