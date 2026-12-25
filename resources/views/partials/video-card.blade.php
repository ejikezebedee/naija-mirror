{{-- A video story: its cover with a play mark, and its headline. $level = heading level; $large = the room's lead video. --}}
@php($level = $level ?? 3)
<article class="video-card{{ ($large ?? false) ? ' video-card-large' : '' }}">
    <div class="video-cover">
        @include('partials.story-image', ['always' => true, 'class' => 'news-card-media', 'sizes' => ($large ?? false) ? '(min-width: 1001px) 800px, calc(100vw - 32px)' : \App\Support\ImageSizes::CARD, 'maxWidth' => ($large ?? false) ? 1200 : 800])
        <span class="play-mark" aria-hidden="true"></span>
    </div>
    <div class="video-text">
        <h{{ $level }}><a href="{{ $item->url() }}">{{ $item->title }}</a></h{{ $level }}>
        @if(($large ?? false) && $item->excerpt)<p>{{ $item->excerpt }}</p>@endif
        @include('partials.story-meta')
    </div>
</article>
