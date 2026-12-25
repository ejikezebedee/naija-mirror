{{-- One story in a list to read down (search results, Latest news). $when: 'time' (hour, under a day heading) or 'date'. --}}
@php($at = $item->publish_at->setTimezone(config('site.display_timezone')))
<article class="story-row tone-{{ $item->coverTone() }}">
    <p class="story-row-when"><time datetime="{{ $item->publish_at->toAtomString() }}" title="{{ $at->format('j M Y, H:i') }}">{{ $at->format($when === 'time' ? 'H:i' : 'j M Y') }}</time></p>
    <div class="story-row-text">
        <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
        @if($item->excerpt)<p>{{ $item->excerpt }}</p>@endif
        <p class="meta"><a href="{{ $item->category->url() }}">{{ $item->category->name }}</a>@include('partials.story-labels')</p>
    </div>
    @if($item->hasPicture())@include('partials.story-image', ['class' => 'story-row-media', 'sizes' => '(min-width: 721px) 200px, 104px', 'maxWidth' => 480])@endif
</article>
