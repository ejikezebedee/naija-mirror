@extends('layouts.admin')
@section('title', 'Report '.$report->reference)
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Accountability / Community reports</div><h1>{{ $report->title }}</h1>
        <p>{{ $report->reference }} · received {{ $report->created_at->format('j M Y, H:i') }} UTC · {{ $report->statusLabel() }}</p></div>
    <a href="{{ route('admin.community-reports') }}">← All reports</a>
</div>
<div class="editor-grid">
    <section class="panel" aria-labelledby="report-text">
        <h2 id="report-text">What the reader reported</h2>
        <p class="muted">Unverified. Treat as a lead, not a fact.</p>
        <dl>
            <dt>Where</dt><dd>{{ \App\Support\Accountability::STATES[$report->state] ?? $report->state }}@if($report->lga) · {{ $report->lga }}@endif @if($report->place) · {{ $report->place }}@endif</dd>
            @if($report->project)<dt>About</dt><dd><a href="{{ $report->project->url() }}" target="_blank" rel="noopener">{{ $report->project->title }}</a></dd>@endif
        </dl>
        <p class="preserve">{{ $report->description }}</p>
        <h3>Reader</h3>
        <p>{{ $report->reporter_name ?: 'No name given' }}@if($report->contact) · contact: {{ $report->contact }}@else · no contact details @endif</p>
    </section>
    <form class="panel" method="post" action="{{ route('admin.community-reports.update', $report) }}">
        @csrf @method('put')
        <h2>Handle</h2>
        <label>Status<select name="status">@foreach(\App\Support\Accountability::REPORT_STATUSES as $key => $label)<option value="{{ $key }}" @selected($report->status === $key)>{{ $label }}</option>@endforeach</select></label>
        <label>Linked project<select name="project_id"><option value="">None</option>@foreach($projects as $p)<option value="{{ $p->id }}" @selected((int) $report->project_id === $p->id)>{{ \Illuminate\Support\Str::limit($p->title, 70) }} ({{ $p->state }})</option>@endforeach</select></label>
        <label>Newsroom note (what was checked, who was called)<textarea name="staff_note" rows="6" maxlength="5000">{{ $report->staff_note }}</textarea></label>
        @if($report->contact)<label class="check"><input type="checkbox" name="forget_contact" value="1"> Delete the reader's contact details now</label>@endif
        <button class="primary">Save</button>
        <p class="muted">To publish what you confirmed, add an update to the project (Accountability → Public projects) with your own source, or write a story in the Accountability section.</p>
    </form>
</div>
@endsection
