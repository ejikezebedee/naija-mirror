@extends('layouts.public')
@section('title', $institution->name.' | Political database | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit(strip_tags((string) $institution->summary) ?: $institution->name.': institution profile with official sources.', 155))
@section('canonical', $institution->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <span>{{ $institution->name }}</span></nav>
    <header class="section-hero">
        <p class="kicker">Institution</p>
        <h1>{{ $institution->name }}</h1>
        <p class="standfirst">{{ $institution->branchLabel() }}</p>
    </header>
    <dl class="pol-facts">
        <div><dt>Country</dt><dd><a href="{{ $institution->country->url() }}">{{ $institution->country->name }}</a></dd></div>
        @if($institution->official_url)<div><dt>Official website</dt><dd>{{ \App\Services\Newsroom\StaffPageText::link($institution->official_url, (string) parse_url($institution->official_url, PHP_URL_HOST), 'rel="noopener" target="_blank"') }}</dd></div>@endif
    </dl>
    @include('politics.partials.summary', ['text' => $institution->summary, 'label' => 'Summary by The Naija Mirror'])
    @include('politics.partials.offices', ['offices' => $current, 'show' => 'figure', 'title' => 'Current officeholders'])
    @include('politics.partials.offices', ['offices' => $past, 'show' => 'figure', 'title' => 'Former officeholders'])
    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $institution])
</article>
@endsection
