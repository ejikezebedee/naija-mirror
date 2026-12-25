{{-- A section's small box on the front page: its newest story with a picture, then headlines, then the way to its own page.
     Expects $id, $title, $url, $articles, and optionally $text (headlines only). Never rendered empty (App\Services\HomePage). --}}
<section class="news-block" aria-labelledby="{{ $id }}" data-area="Home: {{ $title }}">
    <h2 class="block-label" id="{{ $id }}"><a href="{{ $url }}">{{ $title }}</a></h2>
    @if(! ($text ?? false))@include('partials.news-card', ['item' => $articles->first(), 'cardSizes' => \App\Support\ImageSizes::DESK])@endif
    @php($rest = ($text ?? false) ? $articles : $articles->slice(1))
    @if($rest->isNotEmpty())
        <ul class="box-headlines">
            @foreach($rest as $item)
                <li><h3><a href="{{ $item->url() }}">{{ $item->title }}</a></h3> @include('partials.story-labels')</li>
            @endforeach
        </ul>
    @endif
    <a class="block-more" href="{{ $url }}">More {{ $title }} →</a>
</section>
