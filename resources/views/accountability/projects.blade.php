@extends('layouts.public')
@section('title', $heading.' | Accountability | '.config('app.name'))
@section('description', 'Public projects tracked from announcement to completion, with budgets, spending and official sources.')
@section('canonical', route('accountability.projects', array_filter($filters)))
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
        <p>No verified projects match yet.</p>
    @else
    <div class="table-scroll"><table class="acc-table">
        <thead><tr><th scope="col">Project</th><th scope="col">Where</th><th scope="col">Status</th><th scope="col">Budget</th><th scope="col">Spent</th><th scope="col">Due</th></tr></thead>
        <tbody>
        @foreach($projects as $p)
            <tr>
                <th scope="row"><a href="{{ $p->url() }}">{{ $p->title }}</a><br><span class="muted">{{ $A::SECTORS[$p->sector] ?? $p->sector }}</span></th>
                <td>{{ $A::STATES[$p->state] ?? $p->state }}@if($p->lga)<br><span class="muted">{{ $p->lga }}</span>@endif</td>
                <td><span class="acc-status acc-{{ $p->project_status }}">{{ $p->statusLabel() }}</span>@if($p->isOverdue()) <span class="acc-late">past promised date</span>@endif</td>
                <td>{{ $A::naira($p->budget_ngn) }}</td>
                <td>{{ $A::naira($p->spent_ngn) }}@if($pct = $A::percent($p->spent_ngn, $p->budget_ngn))<br><span class="muted">{{ $pct }}%</span>@endif</td>
                <td>{{ $p->expected_completion_on?->format('M Y') ?? '—' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    {{ $projects->links() }}
    @endif
    <p class="muted">Only entries verified against an official source are listed. Amounts are as documented in official records; "—" means no figure has been published. <a href="{{ route('accountability.report') }}">Know something about a project? Tell us.</a></p>
</article>
@endsection
