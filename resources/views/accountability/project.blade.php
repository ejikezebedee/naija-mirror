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
        <div><dt>Responsible office</dt><dd>{{ $project->agency ?: 'Not recorded' }}</dd></div>
        @if($official = $project->liveFigure())<div><dt>Official</dt><dd><a href="{{ $official->url() }}">{{ $official->name }}</a></dd></div>@endif
        @if($project->contractor)<div><dt>Contractor</dt><dd>{{ $project->contractor }}</dd></div>@endif
        @if($project->announced_on)<div><dt>Announced</dt><dd>{{ $project->announced_on->format('j F Y') }}</dd></div>@endif
        @if($project->expected_completion_on)<div><dt>Promised completion</dt><dd>{{ $project->expected_completion_on->format('j F Y') }}</dd></div>@endif
        @if($project->completed_on)<div><dt>Completed</dt><dd>{{ $project->completed_on->format('j F Y') }}</dd></div>@endif
        <div><dt>Latest documented update</dt><dd>@if($latest = $project->updates->first())<time datetime="{{ $latest->happened_on->toDateString() }}">{{ $latest->happened_on->format('j F Y') }}</time>: {{ $latest->title }}@else None yet @endif</dd></div>
        <div><dt>Reference address</dt><dd><a href="{{ $project->url() }}">{{ $project->url() }}</a></dd></div>
    </dl>

    @if($project->promise_text)
        <section class="pol-section" aria-labelledby="acc-promise-title">
            <h2 id="acc-promise-title">What was promised</h2>
            <blockquote class="acc-quote"><p class="preserve">{{ $project->promise_text }}</p>
                @if($project->promise_source_url)<footer><a href="{{ $project->promise_source_url }}" rel="noopener noreferrer external">Where this was said</a></footer>@endif
            </blockquote>
        </section>
    @endif

    <section class="pol-section" aria-labelledby="acc-money-title">
        <h2 id="acc-money-title">Money</h2>
        @if($project->amountsVerified())
            @include('accountability.partials.money', ['budget' => $project->budget_ngn, 'released' => $project->released_ngn, 'spent' => $project->spent_ngn])
            <p class="muted">Amounts as stated in <a href="{{ $project->amount_source_url }}" rel="noopener noreferrer external">this official document</a>. A dash means the document gives no figure.</p>
        @else
            <p>Not verified. We show money figures only when we hold the official document that states them, such as a budget, a contract award or an audit report.</p>
        @endif
    </section>
    @include('politics.partials.summary', ['text' => $project->summary])
    @include('accountability.partials.updates', ['updates' => $project->updates])
    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $project])
    <p><a class="primary" href="{{ route('accountability.report', ['project' => $project->id]) }}">Report something about this project</a></p>
</article>
@endsection
