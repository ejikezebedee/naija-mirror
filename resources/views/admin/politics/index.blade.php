@extends('layouts.admin')
@section('title', 'Political database')
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Editorial / Reference data</div><h1>Political database</h1>
        <p>Nothing is public until it is verified against an official source and published. Records are corrected, never deleted.</p></div>
</div>

<div class="pol-admin-grid">
    @foreach($types as $entry)
        <section class="pol-admin-card" aria-labelledby="pol-card-{{ $entry['type'] }}">
            <h2 id="pol-card-{{ $entry['type'] }}"><a href="{{ route('admin.politics.entity.index', $entry['type']) }}">{{ $entry['def']['plural'] }}</a></h2>
            <p><strong>{{ $entry['total'] }}</strong> in total</p>
            @if($entry['def']['editorial'])
                <p class="muted">
                    @foreach(['draft', 'published', 'unpublished'] as $status){{ ucfirst($status) }}: {{ $entry['byStatus'][$status] ?? 0 }}@unless($loop->last) &middot; @endunless @endforeach
                </p>
            @endif
            @can('politics.manage')<a class="primary" href="{{ route('admin.politics.entity.create', $entry['type']) }}">New {{ strtolower($entry['def']['label']) }}</a>@endcan
        </section>
    @endforeach
</div>

<section class="panel" aria-labelledby="pol-awaiting">
    <h2 id="pol-awaiting">Awaiting verification</h2>
    @php($any = false)
    @foreach($types as $entry)
        @if($entry['awaiting']->isNotEmpty())
            @php($any = true)
            <h3>{{ $entry['def']['plural'] }}</h3>
            <div class="table-scroll">
                <table>
                    <caption class="sr">{{ $entry['def']['plural'] }} awaiting verification</caption>
                    <thead><tr><th scope="col">Record</th><th scope="col">Status</th><th scope="col">Last changed</th></tr></thead>
                    <tbody>
                        @foreach($entry['awaiting'] as $record)
                            <tr>
                                <th scope="row"><a href="{{ route('admin.politics.entity.edit', [$entry['type'], $record->id]) }}">{{ $record->{$entry['def']['title']} }}</a></th>
                                <td><span class="pill">{{ ucfirst($record->status) }}</span></td>
                                <td>{{ $record->updated_at->format('Y-m-d H:i') }} UTC</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endforeach
    @if($resultsAwaiting->isNotEmpty())
        @php($any = true)
        <h3>Election results</h3>
        <div class="table-scroll">
            <table>
                <caption class="sr">Election results awaiting verification</caption>
                <thead><tr><th scope="col">Candidate</th><th scope="col">Election</th><th scope="col">Result status</th><th scope="col">Action</th></tr></thead>
                <tbody>
                    @foreach($resultsAwaiting as $result)
                        <tr>
                            <th scope="row">{{ $result->candidate_name }}</th>
                            <td><a href="{{ route('admin.politics.entity.edit', ['elections', $result->election_id]) }}">{{ $result->election->name }}</a></td>
                            <td>{{ $result->statusLabel() }}</td>
                            <td><a href="{{ route('admin.politics.results.edit', $result) }}">Review</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @unless($any)<p class="muted">Nothing is waiting for verification.</p>@endunless
</section>
@endsection
