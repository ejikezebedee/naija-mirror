@extends('layouts.public')
@section('title', $heading.' | Accountability | '.config('app.name'))
@section('description', 'Public projects in Nigeria tracked from promise to delivery: responsible office, verified amounts, status and the official documents behind each record.')
@section('canonical', route('accountability.projects', array_filter($filters)))
{{-- An empty tracker list is kept out of search indexes until it has records (thin-page guard). --}}
@if($projects->total() === 0)@section('robots', 'noindex,follow')@endif
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
@php($A = \App\Support\Accountability::class)
<article class="pol-page acc-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('accountability') }}">Accountability</a> &rsaquo; <span>{{ $heading }}</span></nav>
    <header class="section-hero"><p class="kicker">Tracker</p><h1>{{ $heading }}</h1></header>

    <form method="get" class="acc-filter" aria-label="Filter projects">
        <label>Sector<select name="sector"><option value="">All sectors</option>@foreach($A::SECTORS as $key => $label)<option value="{{ $key }}" @selected(($filters['sector'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
        <label>State<select name="state"><option value="">All</option>@foreach($A::STATES as $key => $label)<option value="{{ $key }}" @selected(($filters['state'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
        <label>Status<select name="status"><option value="">Any</option>@foreach($A::PROJECT_STATUSES as $key => $label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
        <button>Show</button>
    </form>

    @if($projects->isEmpty())
        @if(array_filter($filters) === [])
            <p class="notice" role="status">The first verified records are being added. Each project appears here only after a member of our newsroom has checked it against an official document, such as a budget, a contract award or a government statement.</p>
        @else
            <p role="status">No verified projects match these filters yet. <a href="{{ route('accountability.projects') }}">Show all projects</a>.</p>
        @endif
    @else
    @include('accountability.partials.project-table', ['projects' => $projects, 'caption' => $heading.': responsible office, promise, verified amount, status and latest documented update'])
    {{ $projects->links() }}
    @endif
    <p class="muted">Only entries verified against an official source are listed. An amount is shown only when we hold the official document that states it; otherwise the table says "Not verified". <a href="{{ route('accountability.report') }}">Know something about a project? Tell us.</a></p>
</article>
@endsection
