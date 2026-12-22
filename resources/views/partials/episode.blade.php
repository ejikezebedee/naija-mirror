{{-- One podcast episode in a list: cover, title, date, duration and an inline player. $level = heading level. --}}
@php($level = $level ?? 2)
@php($cover = $episode->leadMedia?->isPublic() ? $episode->leadMedia->url(480) : \App\Support\Podcast::artworkThumbUrl())
<article class="episode" aria-labelledby="episode-{{ $episode->id }}">
    <a href="{{ $episode->url() }}" class="episode-art" tabindex="-1" aria-hidden="true"><img src="{{ $cover }}" width="160" height="160" alt="" loading="lazy" decoding="async"></a>
    <div class="episode-main">
        @include('partials.episode-meta', ['episode' => $episode, 'kicker' => true])
        <h{{ $level }} id="episode-{{ $episode->id }}" class="episode-title"><a href="{{ $episode->url() }}">{{ $episode->title }}</a></h{{ $level }}>
        <p class="episode-date muted"><time datetime="{{ $episode->publish_at->toAtomString() }}">{{ $episode->publish_at->setTimezone(config('site.display_timezone'))->format('j F Y') }}</time>@if($episode->audio?->durationLabel()) · {{ $episode->audio->durationLabel() }}@endif @if($episode->explicit)· <span class="pill">Explicit</span>@endif</p>
        @unless($compact ?? false)<p>{{ $episode->excerpt }}</p>@endunless
        @if(\App\Support\Members::locks($episode))
            <p><a class="members-tag" href="{{ $episode->url() }}">For members</a></p>
        @elseif($episode->audio)
            <audio controls preload="none" src="{{ $episode->audio->url() }}" aria-label="Play: {{ $episode->title }}"></audio>
        @endif
    </div>
</article>
