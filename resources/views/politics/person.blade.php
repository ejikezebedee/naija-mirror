@extends('layouts.public')
@section('title', $person->name.' | Political database | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit(strip_tags((string) $person->biography) ?: $person->name.': profile with official sources.', 155))
@section('canonical', $person->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <span>{{ $person->name }}</span></nav>
    <header class="section-hero">
        <p class="kicker">Person</p>
        <h1>{{ $person->name }}</h1>
        @if($person->current_role)<p class="standfirst">{{ $person->current_role }}</p>@endif
    </header>

    <dl class="pol-facts">
        @if($person->country)<div><dt>Country</dt><dd><a href="{{ $person->country->url() }}">{{ $person->country->name }}</a></dd></div>@endif
        {{-- A party is named only when its own record is public. --}}
        @if($person->party?->isLive())<div><dt>Party</dt><dd><a href="{{ $person->party->url() }}">{{ $person->party->name }}</a></dd></div>@endif
    </dl>

    @include('politics.partials.summary', ['text' => $person->biography, 'label' => 'Biography (summary by The Naija Mirror)'])

    @include('politics.partials.offices', ['offices' => $offices->filter->isCurrent()->values(), 'show' => 'institution', 'title' => 'Current offices'])
    @include('politics.partials.offices', ['offices' => $offices->reject->isCurrent()->values(), 'show' => 'institution', 'title' => 'Previous offices'])

    @if($sponsored->isNotEmpty())
        <section class="pol-section" aria-labelledby="pol-sponsored">
            <h2 id="pol-sponsored">Sponsored legislation</h2>
            <ul class="pol-list">@foreach($sponsored as $bill)<li><a href="{{ $bill->url() }}">{{ $bill->title }}</a></li>@endforeach</ul>
        </section>
    @endif

    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $person])
</article>
@endsection
