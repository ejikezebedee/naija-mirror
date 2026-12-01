<article class="story">
    @if($image = $item->imageUrl(800))
        <a href="{{ $item->url() }}" tabindex="-1" aria-hidden="true"><img width="800" height="480" loading="lazy" decoding="async" src="{{ $image }}" alt=""></a>
    @endif
    <div class="kicker"><a href="{{ $item->category->url() }}">{{ $item->category->name }}</a> <span class="kind kind-{{ $item->kind->value }}">{{ $item->kind->label() }}</span></div>
    <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
    <p>{{ $item->excerpt }}</p>
    <small>{{ $item->author->name }} · <time datetime="{{ $item->publish_at->toAtomString() }}">{{ $item->publish_at->setTimezone(config('site.display_timezone'))->format('j M Y') }}</time> · {{ $item->isPodcast() && $item->audio ? $item->audio->durationLabel().' listen' : $item->readingMinutes().' min read' }}</small>
</article>
