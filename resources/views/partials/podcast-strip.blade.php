@if(isset($podcasts) && $podcasts->isNotEmpty())
    <section aria-labelledby="podcast-strip-title" data-area="Podcast strip">
        <div class="section-heading"><h2 id="podcast-strip-title"><a href="{{ route('podcast') }}">Latest podcast</a></h2><span><a href="{{ route('podcast') }}">All episodes →</a></span></div>
        <div class="episode-strip">@foreach($podcasts as $episode)@include('partials.episode', ['episode' => $episode, 'level' => 3, 'compact' => true])@endforeach</div>
    </section>
@endif
