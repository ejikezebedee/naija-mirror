{{-- Required: $coverage (collection of visible articles). --}}
@if($coverage->isNotEmpty())
    <section class="pol-section" aria-labelledby="pol-coverage-title">
        <h2 id="pol-coverage-title">Related coverage</h2>
        <ul class="pol-list">
            @foreach($coverage as $article)
                <li><a href="{{ $article->url() }}">{{ $article->title }}</a> <span class="muted">{{ $article->publish_at->setTimezone(config('site.display_timezone'))->format('j F Y') }}</span></li>
            @endforeach
        </ul>
    </section>
@endif
