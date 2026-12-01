@extends('layouts.admin')
@section('title', 'Complaints')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Standards / Complaints</div><h1>Complaints</h1>
        <p>Formal complaints about published content. Aim to decide within {{ \App\Models\Complaint::RESPONSE_DAYS }} days; complainants may appeal within {{ \App\Models\Complaint::APPEAL_DAYS }} days, and a different editor decides the appeal.</p></div>
    <a href="{{ route('complaints') }}" target="_blank" rel="noopener">Public complaints page ↗</a>
</div>
<nav class="filter panel" aria-label="Show">
    <a href="{{ route('admin.complaints') }}" @if($show === 'open') aria-current="page" class="pill" @endif>Open ({{ $counts['open'] }})</a>
    <a href="{{ route('admin.complaints', ['show' => 'appeals']) }}" @if($show === 'appeals') aria-current="page" class="pill" @endif>Appeals waiting ({{ $counts['appeals'] }})</a>
    <a href="{{ route('admin.complaints', ['show' => 'closed']) }}" @if($show === 'closed') aria-current="page" class="pill" @endif>Closed</a>
</nav>
@if($complaints->isEmpty())
    <div class="panel"><p>Nothing here.</p></div>
@else
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Reference</th><th scope="col">Type</th><th scope="col">Article</th><th scope="col">Received</th><th scope="col">Status</th></tr></thead>
    <tbody>@foreach($complaints as $c)<tr>
        <td><a href="{{ route('admin.complaints.show', $c) }}">{{ $c->reference }}</a></td>
        <td>{{ \App\Models\Complaint::TYPES[$c->type] ?? $c->type }}</td>
        <td>{{ $c->article?->title ?? ($c->article_url ? 'link given' : '—') }}</td>
        <td>{{ $c->created_at->format('j M Y') }}@if($c->isOverdue()) <span class="pill">Overdue</span>@endif</td>
        <td>{{ $c->statusLabel() }}@if($c->appeal_status) · {{ \App\Models\Complaint::APPEAL_STATUSES[$c->appeal_status] }}@endif</td></tr>@endforeach</tbody>
</table></div>
{{ $complaints->links() }}
@endif
@endsection
