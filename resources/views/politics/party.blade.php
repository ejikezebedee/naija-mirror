@extends('layouts.public')
@section('title', $party->name.' | Political database | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit(strip_tags((string) $party->summary) ?: $party->name.': profile with official sources.', 155))
@section('canonical', $party->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <a href="{{ $party->country->url() }}">{{ $party->country->name }}</a> &rsaquo; <span>{{ $party->name }}</span></nav>
    <header class="section-hero">
        <p class="kicker">Political party</p>
        <h1>{{ $party->name }}</h1>
        @if($party->abbreviation)<p class="standfirst">Abbreviation: {{ $party->abbreviation }}</p>@endif
    </header>

    @include('politics.partials.summary', ['text' => $party->summary])

    @if($members->isNotEmpty())
        <section class="pol-section" aria-labelledby="pol-members">
            <h2 id="pol-members">People listed with this party</h2>
            <ul class="pol-list">@foreach($members as $member)<li><a href="{{ $member->url() }}">{{ $member->name }}</a>@if($member->current_role) <span class="muted">{{ $member->current_role }}</span>@endif</li>@endforeach</ul>
        </section>
    @endif

    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $party])
</article>
@endsection
