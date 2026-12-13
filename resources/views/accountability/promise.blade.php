@extends('layouts.public')
@section('title', $promise->title.' | Promise tracker | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit($promise->who().': '.$promise->title.' — '.$promise->statusLabel().'.', 155))
@section('canonical', $promise->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
@php($A = \App\Support\Accountability::class)
<article class="pol-page acc-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('accountability') }}">Accountability</a> &rsaquo; <a href="{{ route('accountability.promises') }}">Promise tracker</a> &rsaquo; <span>Promise</span></nav>
    <header class="section-hero">
        <p class="kicker">Promise · {{ $A::SECTORS[$promise->sector] ?? $promise->sector }}</p>
        <h1>{{ $promise->title }}</h1>
        <p class="standfirst"><span class="acc-verdict acc-{{ $promise->commitment_status }}">{{ $promise->statusLabel() }}</span></p>
    </header>

    <dl class="acc-facts">
        <div><dt>Made by</dt><dd>@if($official = $promise->liveFigure())<a href="{{ $official->url() }}">{{ $official->name }}</a>@else{{ $promise->made_by ?? '—' }}@endif</dd></div>
        @if($promise->made_on)<div><dt>When</dt><dd>{{ $promise->made_on->format('j F Y') }}</dd></div>@endif
        @if($promise->deadline_on)<div><dt>Deadline given</dt><dd>{{ $promise->deadline_on->format('j F Y') }}</dd></div>@endif
        <div><dt>Where</dt><dd>{{ $A::STATES[$promise->state] ?? $promise->state }}</dd></div>
    </dl>

    @if($promise->quote)
        <blockquote class="acc-quote"><p class="preserve">{{ $promise->quote }}</p>@if($promise->official_url)<footer><a href="{{ $promise->official_url }}" rel="noopener noreferrer external">Where this was said</a></footer>@endif</blockquote>
    @endif
    @if($promise->summary)
        <section class="pol-section" aria-labelledby="acc-assessment"><h2 id="acc-assessment">Our assessment</h2><p class="preserve">{{ $promise->summary }}</p></section>
    @endif
    @include('accountability.partials.updates', ['updates' => $promise->updates])
    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $promise])
</article>
@endsection
