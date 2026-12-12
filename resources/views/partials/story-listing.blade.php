{{--
    Section pages follow the front page's pattern (owner's request of 2026-12-12): on the first page a lead block (lead
    story, its image, up to three beside it), then a grid of cards; later pages are the card grid only.
    Expects $articles (a paginator, non-empty).
--}}
@php($items = collect($articles->items()))
@php($leadCount = $articles->currentPage() === 1 ? min(4, $items->count()) : 0)
@if($leadCount > 0)
    <section class="news-block news-block-top" aria-label="Lead story" data-area="Section: Lead story">
        @include('partials.lead-block', ['lead' => $items->first(), 'side' => $items->slice(1, $leadCount - 1), 'level' => 2, 'eager' => true])
    </section>
@endif
@if($items->count() > $leadCount)
    <section class="news-block" aria-labelledby="listing-more-title">
        <h2 class="sr" id="listing-more-title">{{ $leadCount > 0 ? 'More stories' : 'Stories' }}</h2>
        <div class="card-row">@foreach($items->slice($leadCount) as $item)@include('partials.news-card')@endforeach</div>
    </section>
@endif
