{{-- "Most read" under a story (App\Services\MostReadList): the front page's ranking and look, headlines and links only.
     No rank numbers: stories are left out here, so the first one shown is often not the site's number 1. --}}
@if(($mostRead ?? []) !== [])
    <section class="most-read" aria-labelledby="most-read-title" data-area="Most read">
        <div class="section-heading"><h2 id="most-read-title">Most read</h2></div>
        <ul class="ranked-list unnumbered" role="list">
            @foreach($mostRead as $story)
                <li><a href="{{ $story['url'] }}">{{ $story['title'] }}</a>@if($story['sign'] !== null) @include('partials.transfer-sign', ['status' => $story['sign']])@endif</li>
            @endforeach
        </ul>
    </section>
@endif
