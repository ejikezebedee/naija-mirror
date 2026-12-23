{{-- The rooms on the front page: videos, the podcast and the weekly shows. Each part appears only when it has something. --}}
@php($bandVideos = $videos ?? collect())
@php($bandPodcasts = $podcasts ?? collect())
@php($schedule = \App\Support\Rooms::schedule())
@if($bandVideos->isNotEmpty())
    <section class="room-band" aria-labelledby="watch-title" data-area="Home: Watch">
        <div class="room-head">
            <h2 id="watch-title"><a href="{{ route('videos') }}">Watch</a></h2>
            <a class="room-more" href="{{ route('videos') }}">All videos</a>
        </div>
        @include('partials.video-card', ['item' => $bandVideos->first(), 'large' => true])
        @if($bandVideos->count() > 1)
            <div class="video-row">@foreach($bandVideos->slice(1, 3) as $item)@include('partials.video-card', ['large' => false])@endforeach</div>
        @endif
    </section>
@endif
@if($schedule !== [])
    <section class="show-week" aria-labelledby="week-title" data-area="Home: Weekly shows">
        <h2 id="week-title">New every week</h2>
        <ul>
            @foreach($schedule as $show)
                <li><span class="show-day">{{ $show['day'] }}</span><strong>{{ $show['show'] }}</strong>@if($show['about'] !== '')<span>{{ $show['about'] }}</span>@endif</li>
            @endforeach
        </ul>
    </section>
@endif
@include('partials.podcast-strip', ['podcasts' => $bandPodcasts])
