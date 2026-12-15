@extends('layouts.public')
@section('title', 'Corrections | '.config('app.name'))
@section('description', 'Corrections, clarifications and updates to The Naija Mirror’s journalism.')
@section('canonical', $corrections->currentPage() > 1 ? $corrections->url($corrections->currentPage()) : route('corrections'))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('WebPage', $corrections->currentPage() > 1 ? $corrections->url($corrections->currentPage()) : route('corrections'), 'Corrections and clarifications', 'Corrections, clarifications and updates to The Naija Mirror’s journalism.', [['name' => 'Home', 'item' => route('home')], ['name' => 'Corrections', 'item' => route('corrections')]], $updated ?? null)])@endsection
@section('content')
<article class="article-page">
    <h1>Corrections and clarifications</h1>
    @include('pages.partials.updated')
    <p><a class="primary" href="{{ route('contact', ['category' => 'corrections']) }}">Report an error or request a reply</a> <a href="{{ route('complaints') }}">Make a formal complaint</a></p>
    @if($policy)
        <div class="article-body">{!! $policy !!}</div>
    @else
        <p class="standfirst">When we get something wrong we correct it openly and note the change on the article.</p>
    @endif
    <h2>Recent corrections</h2>
    <ol class="timeline">
        @forelse($corrections as $correction)
            <li>
                <strong>{{ $correction->label() }}</strong> ·
                <time datetime="{{ $correction->published_at->toAtomString() }}">{{ $correction->published_at->setTimezone(config('site.display_timezone'))->format('j F Y') }}</time> ·
                <a href="{{ $correction->article->url() }}">{{ $correction->article->title }}</a>
                {{-- Never a movement website's address or the page of a source shown unlinked (Services\Newsroom\ReaderText). --}}
                <p class="preserve">{{ \App\Services\Newsroom\ReaderText::forSources($correction->article->sourceRecords)->note($correction->note) }}</p>
            </li>
        @empty
            <li class="muted">No corrections have been published.</li>
        @endforelse
    </ol>
    {{ $corrections->links() }}
</article>
@endsection
