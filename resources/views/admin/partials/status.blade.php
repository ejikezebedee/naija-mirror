@if($article->isVisible())
    <span class="pill pill-ok">Live</span>
@elseif($article->status->value === 'scheduled')
    <span class="pill pill-wait">Scheduled {{ $article->publish_at?->format('d M H:i') }}</span>
@else
    <span class="pill pill-{{ $article->status->value }}">{{ $article->status->label() }}</span>
@endif
@if($article->embargo_until?->isFuture())<span class="pill pill-embargo">Embargo</span>@endif
