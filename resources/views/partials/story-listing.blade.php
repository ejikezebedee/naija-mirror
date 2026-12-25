{{--
    Section pages follow the front page's pattern (owner's request of 2026-12-12): on the first page a lead block (lead
    story, its image, up to three beside it), then a grid of cards; later pages are the card grid only.
    Expects $articles (a paginator, non-empty).
--}}
@php($items = collect($articles->items()))
@php($leadCount = $articles->currentPage() === 1 ? min(4, $items->count()) : 0)
{{-- The lead is the newest of these four that is news with a photograph, else simply the newest (as on the front page, HomePage rule 2). --}}
@php($top = $items->take($leadCount))
@php($lead = $top->first(fn ($a) => $a->photo() !== null && ! in_array($a->kind->value, \App\Services\HomePage::NOT_LIFTED_FOR_PHOTO, true)) ?? $top->first())
@if($leadCount > 0)
    <section class="news-block news-block-top" aria-label="Lead story" data-area="Section: Lead story">
        @include('partials.lead-block', ['lead' => $lead, 'side' => $top->reject(fn ($a) => $a->is($lead)), 'level' => 2, 'eager' => true])
    </section>
@endif
@if($items->count() > $leadCount)
    <section class="news-block" aria-labelledby="listing-more-title">
        <h2 class="sr" id="listing-more-title">{{ $leadCount > 0 ? 'More stories' : 'Stories' }}</h2>
        <div class="card-row listing-cards">@foreach($items->slice($leadCount) as $item)@include('partials.news-card')@endforeach</div>
    </section>
@endif
