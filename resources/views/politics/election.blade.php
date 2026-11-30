@extends('layouts.public')
@section('title', $election->name.' | Elections | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit(strip_tags((string) $election->summary) ?: $election->name.': results with their status and official sources.', 155))
@section('canonical', $election->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <a href="{{ $election->country->url() }}">{{ $election->country->name }}</a> &rsaquo; <span>{{ $election->name }}</span></nav>
    <header class="section-hero">
        <p class="kicker">{{ $election->typeLabel() }} election</p>
        <h1>{{ $election->name }}</h1>
    </header>

    <dl class="pol-facts">
        <div><dt>Country</dt><dd>{{ $election->country->name }}</dd></div>
        @if($election->scope)<div><dt>Scope</dt><dd>{{ $election->scope }}</dd></div>@endif
        @if($election->election_date)<div><dt>Date</dt><dd><time datetime="{{ $election->election_date->toDateString() }}">{{ $election->election_date->format('j F Y') }}</time></dd></div>@endif
    </dl>

    @include('politics.partials.summary', ['text' => $election->summary])

    <section class="pol-section" aria-labelledby="pol-results">
        <h2 id="pol-results">Results</h2>
        @if($results->isEmpty())
            <p class="muted">No verified results are published for this election yet.</p>
        @else
            @if($results->flatten()->contains(fn ($row) => $row->result_status === 'provisional'))
                <p class="notice" role="note">Some figures below are provisional. Provisional figures are not final and may change.</p>
            @endif
            @foreach($results as $constituency => $rows)
                <div class="table-scroll">
                    <table class="pol-table">
                        <caption>{{ $constituency }}</caption>
                        <thead><tr><th scope="col">Candidate</th><th scope="col">Party</th><th scope="col">Votes</th><th scope="col">Share</th><th scope="col">Status of this figure</th><th scope="col">Outcome</th><th scope="col">Source</th></tr></thead>
                        <tbody>
                            @foreach($rows as $row)
                                <tr>
                                    <th scope="row">@if($row->figure?->isLive())<a href="{{ $row->figure->url() }}">{{ $row->candidate_name }}</a>@else{{ $row->candidate_name }}@endif</th>
                                    <td>@if($row->party?->isLive())<a href="{{ $row->party->url() }}">{{ $row->party->name }}</a>@else<span class="muted">Not stated</span>@endif</td>
                                    <td>{{ $row->votes !== null ? number_format($row->votes) : 'Not stated' }}</td>
                                    <td>{{ $row->vote_share !== null ? rtrim(rtrim($row->vote_share, '0'), '.').'%' : 'Not stated' }}</td>
                                    <td><span class="pol-status pol-status-{{ $row->result_status }}">{{ $row->statusLabel() }}</span></td>
                                    <td>{{ $row->is_winner ? 'Declared winner' : 'Not declared winner' }}@if($row->declared_at) <span class="muted">({{ $row->declared_at->format('j F Y') }})</span>@endif</td>
                                    <td>@if($row->source_url)<a href="{{ $row->source_url }}" rel="noopener noreferrer external">{{ $row->source_name }}</a>@else{{ $row->source_name }}@endif<br><span class="muted">retrieved {{ $row->retrieved_at->format('j F Y') }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        @endif
    </section>

    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $election])
</article>
@endsection
