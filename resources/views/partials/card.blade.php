<article class="story{{ $item->hasPicture() ? '' : ' is-cover tone-'.$item->coverTone() }}">
    @include('partials.story-image', ['sizes' => \App\Support\ImageSizes::CARD])
    <div class="kicker"><a href="{{ $item->category->url() }}">{{ $item->category->name }}</a> <span class="kind kind-{{ $item->kind->value }}">{{ $item->kind->label() }}</span></div>
    <h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3>
    <p>{{ $item->excerpt }}</p>
    @if($item->transferSign() !== null)<p>@include('partials.transfer-sign', ['status' => $item->transferSign()])</p>@endif
    <small>{{ $item->isSponsored() ? 'Paid for by '.$item->sponsor : $item->author->name }} · <time datetime="{{ $item->publish_at->toAtomString() }}">{{ $item->publish_at->setTimezone(config('site.display_timezone'))->format('j M Y') }}</time> · {{ $item->isPodcast() && $item->audio ? $item->audio->durationLabel().' listen' : $item->readingMinutes().' min read' }}</small>
</article>
