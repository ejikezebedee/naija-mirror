@extends('layouts.public')
@section('title', 'Latest updates | '.config('app.name'))
@section('description', 'The latest reporting from The Naija Mirror, by section and publication time.')
@section('robots', 'noindex,follow')
@section('canonical', route('latest'))
@push('head')
<script src="{{ asset('assets/latest.js') }}?v=1" defer></script>
<link rel="stylesheet" href="{{ asset('assets/latest.css') }}?v=1">
@endpush
@section('content')
<section class="updates" data-version="{{ $version }}" aria-labelledby="latest-title">
    <header class="section-hero">
        <div class="kicker">The Naija Mirror / West Africa Time</div>
        <h1 id="latest-title">Latest updates</h1>
    </header>
    <form method="get" action="{{ route('latest') }}">
        <label for="desk">Section</label>
        <select id="desk" name="desk">
            <option value="">All sections</option>
            @if($desk !== '' && ! $desks->has($desk))
                <option selected value="{{ $desk }}">No current stories</option>
            @endif
            @foreach($desks as $slug => $name)
                <option value="{{ $slug }}" @selected($desk === (string) $slug)>{{ $name }}</option>
            @endforeach
        </select>
        <button type="submit">Show stories</button>
    </form>
    <p class="muted" role="status" id="update-status">Showing {{ $desk === '' ? $articles->count() : $articles->whereStrict('category.slug', $desk)->count() }} of the latest {{ $articles->count() }} reports.</p>
    <a id="update-link" hidden href="{{ route('latest', $desk === '' ? [] : ['desk' => $desk]) }}">Show new updates</a>
    @forelse($articles->filter(fn ($story) => $desk === '' || $story->category->slug === $desk)->groupBy(fn ($story) => $story->publishedAt()->copy()->setTimezone('Africa/Lagos')->format('l, j F Y')) as $day => $group)
        <h2>{{ $day }}</h2>
        @foreach($group as $story)
            <article>
                <time datetime="{{ $story->publishedAt()->toAtomString() }}">{{ $story->publishedAt()->copy()->setTimezone('Africa/Lagos')->format('H:i') }} WAT</time>
                <div>
                    <div class="kicker">{{ $story->category->name }} / {{ $story->kind->label() }}</div>
                    <h3><a href="{{ $story->url() }}">{{ $story->title }}</a></h3>
                </div>
            </article>
        @endforeach
    @empty
        <p>No reports in this selection. <a href="{{ route('latest') }}">View all sections</a></p>
    @endforelse
</section>
@endsection
