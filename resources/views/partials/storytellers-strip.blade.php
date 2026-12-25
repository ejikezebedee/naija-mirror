{{-- The front page's one line from the Storytellers: the newest personal story, only while there is one (App\Support\StoryRoom). --}}
@if($tale = \App\Support\StoryRoom::newest())
    @include('storytellers._css')
    <section class="tale-strip" aria-labelledby="tale-strip-title" data-area="Home: Storytellers">
        @if($tale['picture']){!! $tale['picture'] !!}@else<span class="tale-moon" aria-hidden="true"></span>@endif
        <div>
            <h2 id="tale-strip-title"><a href="{{ route('storytellers') }}">Storytellers</a></h2>
            <h3 dir="auto"><a href="{{ $tale['url'] }}">{{ $tale['title'] }}</a></h3>
            <p class="tale-by">A personal story told by <strong>{{ $tale['teller'] }}</strong>@if($tale['place'] !== ''), {{ $tale['place'] }}@endif</p>
        </div>
        <a class="room-more" href="{{ route('storytellers') }}">All stories</a>
    </section>
@endif
