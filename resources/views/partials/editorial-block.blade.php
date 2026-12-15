{{-- Required: $block (App\Services\HomePage rule 6): an open editorial section's block on the front page, a row of cards
     of stories not shown elsewhere on the page. Never rendered empty: HomePage adds a block only with stories. --}}
<section class="news-block news-block-editorial" aria-labelledby="editorial-{{ $block['slug'] }}" data-area="Home: {{ $block['title'] }}">
    <div class="block-head">
        <h2 class="block-label" id="editorial-{{ $block['slug'] }}"><a href="{{ $block['url'] }}">{{ $block['title'] }}</a></h2>
        <a class="block-more" href="{{ $block['url'] }}">More {{ $block['title'] }} →</a>
    </div>
    <div class="card-row">@foreach($block['articles'] as $item)@include('partials.news-card')@endforeach</div>
</section>
