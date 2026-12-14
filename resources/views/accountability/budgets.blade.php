@extends('layouts.public')
@section('title', 'Budget tracker | Accountability | '.config('app.name'))
@section('description', 'Approved budget allocations compared with documented releases and spending, from official budget documents.')
@section('canonical', route('accountability.budgets', array_filter($filters)))
@section('robots', \App\Support\Robots::for($lines->isNotEmpty()))
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
@php($A = \App\Support\Accountability::class)
<article class="pol-page acc-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('accountability') }}">Accountability</a> &rsaquo; <span>Budget tracker</span></nav>
    <header class="section-hero"><p class="kicker">Tracker</p><h1>Budget tracker</h1>
        <p class="standfirst">What was approved, what was released and what was spent, line by line, from official budget and implementation documents.</p></header>

    <form method="get" class="acc-filter" aria-label="Filter budget lines">
        <label>Year<select name="year"><option value="">All years</option>@foreach($years as $year)<option value="{{ $year }}" @selected((int) ($filters['year'] ?? 0) === (int) $year)>{{ $year }}</option>@endforeach</select></label>
        <label>Government<select name="state"><option value="">All</option>@foreach($A::STATES as $key => $label)<option value="{{ $key }}" @selected(($filters['state'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
        <button>Show</button>
    </form>

    @if($lines->isEmpty())
        <p>No verified budget lines match yet.</p>
    @else
        <section class="pol-section" aria-labelledby="acc-by-sector">
            <h2 id="acc-by-sector">By sector</h2>
            <div class="table-scroll"><table class="acc-table">
                <thead><tr><th scope="col">Sector</th><th scope="col">Approved</th><th scope="col">Released</th><th scope="col">Spent</th><th scope="col">Spent of approved</th></tr></thead>
                <tbody>@foreach($bySector as $sector => $sum)<tr><th scope="row">{{ $A::SECTORS[$sector] ?? $sector }} <span class="muted">({{ $sum['lines'] }})</span></th><td>{{ $A::naira($sum['approved']) }}</td><td>{{ $A::naira($sum['released']) }}</td><td>{{ $A::naira($sum['spent']) }}</td><td>{{ ($pct = $A::percent($sum['spent'], $sum['approved'])) !== null ? $pct.'%' : '—' }}</td></tr>@endforeach</tbody>
            </table></div>
        </section>

        <section class="pol-section" aria-labelledby="acc-lines">
            <h2 id="acc-lines">Budget lines</h2>
            <div class="table-scroll"><table class="acc-table">
                <thead><tr><th scope="col">Line</th><th scope="col">Year</th><th scope="col">Government</th><th scope="col">Approved</th><th scope="col">Released</th><th scope="col">Spent</th><th scope="col">Source</th></tr></thead>
                <tbody>
                @foreach($lines as $line)
                    <tr id="budget-{{ $line->id }}">
                        <th scope="row">{{ $line->title }}@if($line->agency)<br><span class="muted">{{ $line->agency }}</span>@endif</th>
                        <td>{{ $line->fiscal_year }}</td><td>{{ $A::STATES[$line->state] ?? $line->state }}</td>
                        <td>{{ $A::naira($line->approved_ngn) }}</td><td>{{ $A::naira($line->released_ngn) }}</td>
                        <td>{{ $A::naira($line->spent_ngn) }}@if(($pct = $A::percent($line->spent_ngn, $line->approved_ngn)) !== null)<br><span class="muted">{{ $pct }}%</span>@endif</td>
                        <td>@if($line->official_url)<a href="{{ $line->official_url }}" rel="noopener noreferrer external">Document</a>@elseif($line->sources->first()?->url)<a href="{{ $line->sources->first()->url }}" rel="noopener noreferrer external">{{ $line->sources->first()->source_name }}</a>@else{{ $line->sources->first()?->source_name ?? '—' }}@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    @endif
    <p class="muted">Figures are copied from the official documents linked in each line; "—" means the figure has not been published. A gap between approved and spent is not by itself proof of wrongdoing: see the note on each line and our reporting.</p>
</article>
@endsection
