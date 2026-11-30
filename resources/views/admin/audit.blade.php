@extends('layouts.admin')
@section('title', 'Audit log')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Administration / Audit</div><h1>Audit log</h1><p>Append-only, hash-chained record of sign-ins, permission changes and editorial actions.</p></div>
    <a href="{{ route('admin.audit.export') }}">Export (JSON Lines)</a>
</div>
<div class="panel">
    @if($brokenAt === null)
        <p class="pill pill-ok">Hash chain verified: intact.</p>
    @elseif($brokenAt === 'deferred')
        <p class="muted">Chain too long to verify on page load; run <code>php artisan audit:verify</code> (scheduled daily).</p>
    @else
        <p class="error" role="alert">Integrity check failed at record #{{ $brokenAt }}. Investigate immediately and compare with the offsite export.</p>
    @endif
    <p class="muted">The chain detects edits or deletions made through the database after the fact. It does not prevent a database administrator from rewriting it entirely; keep regular offsite exports for independent verification.</p>
</div>
<form class="filter panel" method="get">
    <label>Event starts with<input name="event" maxlength="70" value="{{ $filters['event'] ?? '' }}" placeholder="auth. / article. / staff."></label>
    <button>Filter</button>
</form>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">#</th><th scope="col">UTC</th><th scope="col">Staff</th><th scope="col">Event</th><th scope="col">Subject</th><th scope="col">Details</th><th scope="col">IP</th></tr></thead>
        <tbody>
        @forelse($logs as $row)
            <tr>
                <td>{{ $row->id }}</td>
                <td>{{ $row->created_at?->format('Y-m-d H:i:s') }}</td>
                <td>{{ $row->user?->name ?? ($row->user_id ? 'Former staff' : 'System / visitor') }}</td>
                <td><code>{{ $row->event }}</code></td>
                <td>{{ $row->subject }}</td>
                <td>@if($row->context)<code>{{ json_encode($row->context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code>@endif</td>
                <td>{{ $row->ip }}</td>
            </tr>
        @empty
            <tr><td colspan="7">No activity recorded.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $logs->links() }}
@endsection
