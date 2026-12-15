@extends('layouts.public')
@section('title', 'Promise tracker | Accountability | '.config('app.name'))
@section('description', 'Public commitments by officials and governments, and what became of them, with the original source.')
@section('canonical', route('accountability.promises', array_filter($filters)))
@section('robots', \App\Support\Robots::for($promises->total() > 0))
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
@php($A = \App\Support\Accountability::class)
<article class="pol-page acc-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('accountability') }}">Accountability</a> &rsaquo; <span>Promise tracker</span></nav>
    <header class="section-hero"><p class="kicker">Tracker</p><h1>Promise tracker</h1>
        <p class="standfirst">What officials promised, in their own words, and our evidence-based assessment of what happened.</p></header>

    <ul class="acc-tally">
        @foreach($A::COMMITMENT_STATUSES as $key => $label)
            <li><a href="{{ route('accountability.promises', ['status' => $key]) }}" class="acc-verdict acc-{{ $key }}">{{ $label }}</a> <strong>{{ $tally[$key] ?? 0 }}</strong></li>
        @endforeach
    </ul>

    <form method="get" class="acc-filter" aria-label="Filter promises">
        <label>Assessment<select name="status"><option value="">All</option>@foreach($A::COMMITMENT_STATUSES as $key => $label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
        <label>State<select name="state"><option value="">All</option>@foreach($A::STATES as $key => $label)<option value="{{ $key }}" @selected(($filters['state'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
        <button>Show</button>
    </form>

    @forelse($promises as $p)
        <section class="acc-promise">
            <h2><a href="{{ $p->url() }}">{{ $p->title }}</a></h2>
            <p class="muted">{{ $p->who() }}@if($p->made_on) · {{ $p->made_on->format('j M Y') }}@endif · {{ $A::STATES[$p->state] ?? $p->state }}</p>
            <p><span class="acc-verdict acc-{{ $p->commitment_status }}">{{ $p->statusLabel() }}</span>@if($p->deadline_on) <span class="muted">Deadline {{ $p->deadline_on->format('j M Y') }}</span>@endif</p>
        </section>
    @empty
        <p>No verified promises match yet.</p>
    @endforelse
    {{ $promises->links() }}
</article>
@endsection
