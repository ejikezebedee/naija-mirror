@extends('layouts.admin')
@section('title', 'Community reports')
@section('content')
@php($statuses = \App\Support\Accountability::REPORT_STATUSES)
<div class="admin-heading">
    <div><div class="kicker">Accountability / Community reports</div><h1>Community reports</h1>
        <p>Readers' reports about public projects and services. Check each one independently before reporting on it; nothing here is published automatically. Contact details are deleted after {{ \App\Models\CommunityReport::CONTACT_RETENTION_DAYS }} days.</p></div>
</div>
<nav class="filter panel" aria-label="Show">
    <a href="{{ route('admin.community-reports') }}" @if(! $status) aria-current="page" class="pill" @endif>To handle ({{ ($counts['new'] ?? 0) + ($counts['checking'] ?? 0) }})</a>
    @foreach($statuses as $key => $label)<a href="{{ route('admin.community-reports', ['status' => $key]) }}" @if($status === $key) aria-current="page" class="pill" @endif>{{ $label }} ({{ $counts[$key] ?? 0 }})</a>@endforeach
</nav>
@if($reports->isEmpty())
    <div class="panel"><p>No reports here.</p></div>
@else
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Reference</th><th scope="col">Report</th><th scope="col">Where</th><th scope="col">Received</th><th scope="col">Status</th></tr></thead>
    <tbody>
    @foreach($reports as $r)
        <tr><td><a href="{{ route('admin.community-reports.show', $r) }}">{{ $r->reference }}</a></td>
            <td>{{ $r->title }}@if($r->project)<br><span class="muted">About: {{ $r->project->title }}</span>@endif</td>
            <td>{{ $r->state }}@if($r->lga) · {{ $r->lga }}@endif</td>
            <td>{{ $r->created_at->format('j M Y H:i') }}</td>
            <td>{{ $r->statusLabel() }}@if($r->handler)<br><span class="muted">{{ $r->handler->name }}</span>@endif</td></tr>
    @endforeach
    </tbody>
</table></div>
{{ $reports->links() }}
@endif
@endsection
