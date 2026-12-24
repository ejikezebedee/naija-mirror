{{-- Every picture of a product: swiped on a phone, picked with the small previews, opened large with a tap (site.js).
     Without scripts the previews are plain links to the pictures. $pictures = Product::gallery(). --}}
@php($renderer = \App\Services\Content\Renderers\MediaImageRenderer::class)
<div class="gallery" data-gallery>
    <div class="gallery-strip" tabindex="0" role="group" aria-label="Pictures of {{ $product->name }}">
        @foreach($pictures as $view => $picture)
        <figure id="picture-{{ $view }}"><a href="{{ $picture->url(1600) }}" data-zoom>{!! $renderer::picture($picture, $product->name.', '.mb_strtolower(\App\Models\Product::VIEWS[$view]), '(min-width: 901px) 620px, calc(100vw - 32px)', ! $loop->first, $loop->first) !!}</a></figure>
        @endforeach
    </div>
    @if($pictures->count() > 1)
    <nav class="gallery-previews" aria-label="Choose a picture">
        @foreach($pictures as $view => $picture)<a href="#picture-{{ $view }}" @if($loop->first) aria-current="true" @endif><img src="{{ $picture->url(480) }}" width="84" height="84" alt="" loading="lazy"><span>{{ \App\Models\Product::VIEWS[$view] }}</span></a>@endforeach
    </nav>
    @endif
</div>
