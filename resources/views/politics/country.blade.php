@extends('layouts.public')
@section('title', $country->name.' | Political database | '.config('app.name'))
@section('description', 'Verified parties, people, legislation and elections for '.$country->name.', each with its official source.')
@section('canonical', $country->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <span>{{ $country->name }}</span></nav>
    <header class="section-hero">
        <p class="kicker">Country</p>
        <h1>{{ $country->name }}</h1>
    </header>

    @include('politics.partials.summary', ['text' => $country->summary])

    @foreach([['Political parties', $parties, 'name'], ['People', $people, 'name'], ['Legislation', $legislation, 'title'], ['Elections', $elections, 'name']] as [$heading, $records, $field])
        <section class="pol-section" aria-labelledby="pol-{{ Str::slug($heading) }}">
            <h2 id="pol-{{ Str::slug($heading) }}">{{ $heading }}</h2>
            @forelse($records as $record)
                @if($loop->first)<ul class="pol-list">@endif
                <li><a href="{{ $record->url() }}">{{ $record->{$field} }}</a></li>
                @if($loop->last)</ul>@endif
            @empty
                <p class="muted">No verified records yet.</p>
            @endforelse
        </section>
    @endforeach

    @include('politics.partials.coverage', ['coverage' => $coverage])
    @if($country->sources->isNotEmpty())@include('politics.partials.provenance', ['record' => $country])@endif
</article>
@endsection
