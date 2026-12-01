@extends('layouts.public')
@section('title', $project->title.' | Project tracker | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit(strip_tags((string) $project->summary) ?: $project->title.': status, budget and spending with official sources.', 155))
@section('canonical', $project->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
@php($A = \App\Support\Accountability::class)
<article class="pol-page acc-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('accountability') }}">Accountability</a> &rsaquo; <a href="{{ route('accountability.projects', ['sector' => $project->sector]) }}">{{ $A::SECTORS[$project->sector] ?? $project->sector }}</a> &rsaquo; <span>Project</span></nav>
    <header class="section-hero">
        <p class="kicker">Public project · {{ $A::STATES[$project->state] ?? $project->state }}</p>
        <h1>{{ $project->title }}</h1>
        <p class="standfirst"><span class="acc-status acc-{{ $project->project_status }}">{{ $project->statusLabel() }}</span>@if($project->isOverdue()) <span class="acc-late">Past the promised completion date</span>@endif</p>
    </header>

    <dl class="acc-facts">
        @if($project->lga)<div><dt>Location</dt><dd>{{ $project->lga }}</dd></div>@endif
        @if($project->agency)<div><dt>Responsible</dt><dd>{{ $project->agency }}</dd></div>@endif
        @if($project->figure)<div><dt>Official</dt><dd><a href="{{ $project->figure->url() }}">{{ $project->figure->name }}</a></dd></div>@endif
        @if($project->contractor)<div><dt>Contractor</dt><dd>{{ $project->contractor }}</dd></div>@endif
        @if($project->announced_on)<div><dt>Announced</dt><dd>{{ $project->announced_on->format('j F Y') }}</dd></div>@endif
        @if($project->expected_completion_on)<div><dt>Promised completion</dt><dd>{{ $project->expected_completion_on->format('j F Y') }}</dd></div>@endif
        @if($project->completed_on)<div><dt>Completed</dt><dd>{{ $project->completed_on->format('j F Y') }}</dd></div>@endif
    </dl>

    @include('accountability.partials.money', ['budget' => $project->budget_ngn, 'released' => $project->released_ngn, 'spent' => $project->spent_ngn])
    @include('politics.partials.summary', ['text' => $project->summary])
    @include('accountability.partials.updates', ['updates' => $project->updates])
    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $project])
    <p><a class="primary" href="{{ route('accountability.report', ['project' => $project->id]) }}">Report something about this project</a></p>
</article>
@endsection
