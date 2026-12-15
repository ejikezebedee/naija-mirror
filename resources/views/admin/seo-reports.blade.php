@extends('layouts.admin')
@section('title', 'SEO reports')
@section('content')
@php($labels = ['error' => 'Must fix', 'warn' => 'Recommendation', 'info' => 'Note'])
<div class="admin-heading">
    <div><div class="kicker">Search / Reports</div><h1>SEO reports</h1>
        <p>Every morning at 05:10 the site checks itself the way Google reads it: sitemaps, pages, structured data, links, images and story quality. Pages are rendered inside the site; nothing outside it is fetched and no reader numbers change. These are measurements of this site at that time, not a ranking forecast.</p></div>
    <form method="post" action="{{ route('admin.seo.reports.run') }}">@csrf<button @disabled($running)>{{ $running ? 'Checks started recently' : 'Run checks now' }}</button></form>
</div>

@if(! $report)
    <div class="panel"><p>No reports yet. The first one appears after the next morning run, or after <strong>Run checks now</strong>.</p></div>
@else
    <div class="panel">
        <h2>Report of {{ \Illuminate\Support\Carbon::parse($report['generated_at'])->format('j M Y, H:i') }} UTC</h2>
        <div class="metrics">
            <div class="metric"><small>Must fix</small><strong>{{ number_format($report['totals']['error'] ?? 0) }}</strong></div>
            <div class="metric"><small>Recommendations</small><strong>{{ number_format($report['totals']['warn'] ?? 0) }}</strong></div>
            <div class="metric"><small>Notes</small><strong>{{ number_format($report['totals']['info'] ?? 0) }}</strong></div>
            <div class="metric"><small>Pages rendered</small><strong>{{ number_format($report['stats']['pages_rendered'] ?? 0) }}</strong></div>
            <div class="metric"><small>Sitemap addresses</small><strong>{{ number_format($report['stats']['sitemap_urls'] ?? 0) }}</strong></div>
        </div>
        <p class="muted">Checks: {{ implode(', ', $report['checks']) }}. Up to {{ $report['limit'] }} pages, {{ $report['duration_seconds'] }} s.
            @if($c = $report['comparison'] ?? null) Since the report of {{ \Illuminate\Support\Carbon::parse($c['previous_report'])->format('j M H:i') }}: {{ $c['new'] }} new ({{ $c['new_errors'] }} must fix), {{ $c['resolved'] }} resolved. @else First report of these checks; nothing to compare with yet. @endif</p>
        <p>Download: <a href="{{ route('admin.seo.reports.export', [$name, 'csv']) }}">CSV</a> · <a href="{{ route('admin.seo.reports.export', [$name, 'json']) }}">JSON</a> · <a href="{{ route('admin.seo.reports.export', [$name, 'md']) }}">Markdown</a></p>
    </div>

    <form class="filter panel" method="get" aria-label="Filter findings">
        <input type="hidden" name="report" value="{{ $name }}">
        <label>Level<select name="severity"><option value="">All</option>@foreach($labels as $value => $label)<option value="{{ $value }}" @selected($filters['severity'] === $value)>{{ $label }}</option>@endforeach</select></label>
        <label>Check<select name="check"><option value="">All</option>@foreach($checks as $check)<option value="{{ $check }}" @selected($filters['check'] === $check)>{{ $check }}</option>@endforeach</select></label>
        <label>Contains<input type="search" name="q" value="{{ $filters['q'] }}" maxlength="100"></label>
        <button>Apply</button>
    </form>

    <div class="panel table-scroll">
        <h2>Findings ({{ number_format(count($findings)) }} of {{ number_format(count($report['findings'])) }})</h2>
        <table>
            <thead><tr><th scope="col">Level</th><th scope="col">Check</th><th scope="col">Address</th><th scope="col">Finding</th></tr></thead>
            <tbody>
            @forelse(array_slice($findings, 0, 500) as $f)
                <tr class="check-{{ $f['severity'] }}"><td>{{ $labels[$f['severity']] ?? $f['severity'] }}</td><td>{{ $f['check'] }}<br><small>{{ $f['code'] }}</small></td><td class="preserve">{{ $f['url'] }}</td><td>{{ $f['message'] }}</td></tr>
            @empty
                <tr><td colspan="4">No findings{{ $filters['severity'] || $filters['check'] || $filters['q'] !== '' ? ' match these filters' : '' }}.</td></tr>
            @endforelse
            </tbody>
        </table>
        @if(count($findings) > 500)<p class="muted">The first 500 are shown; the downloads hold all of them.</p>@endif
    </div>
@endif

@if($history)
    <div class="panel table-scroll">
        <h2>History</h2>
        <table>
            <thead><tr><th scope="col">Report</th><th scope="col">Checks</th><th scope="col">Must fix</th><th scope="col">Recommendations</th><th scope="col">Notes</th><th scope="col">New</th><th scope="col">Resolved</th></tr></thead>
            <tbody>
            @foreach($history as $row)
                <tr>
                    <td><a href="{{ route('admin.seo.reports', ['report' => $row['name']]) }}" @if($row['name'] === $name) aria-current="true" @endif>{{ \Illuminate\Support\Carbon::parse($row['generated_at'])->format('j M Y, H:i') }}</a></td>
                    <td>{{ implode(', ', $row['checks']) }}</td>
                    <td>{{ $row['totals']['error'] ?? 0 }}</td><td>{{ $row['totals']['warn'] ?? 0 }}</td><td>{{ $row['totals']['info'] ?? 0 }}</td>
                    <td>{{ $row['comparison']['new'] ?? '–' }}</td><td>{{ $row['comparison']['resolved'] ?? '–' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="muted">The newest 60 runs are kept. How to read and act on findings: docs/seo/AUTOMATION-RUNBOOK.md.</p>
    </div>
@endif
@endsection
