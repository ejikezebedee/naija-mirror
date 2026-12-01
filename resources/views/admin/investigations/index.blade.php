@extends('layouts.admin')
@section('title', 'Investigations')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Investigations</div><h1>Investigations</h1>
        <p>Restricted. You see only the investigations whose team you are on. Evidence files are stored encrypted; every view, download and reveal is recorded in the audit log.</p></div>
</div>
@if($canCreate)
<details class="panel" @if($investigations->isEmpty()) open @endif><summary><strong>Open an investigation</strong></summary>
    <form method="post" action="{{ route('admin.investigations.store') }}">
        @csrf
        <div class="editor-grid">
            <div>
                <label>Codename<input name="codename" maxlength="120" required value="{{ old('codename') }}" placeholder="e.g. Project Kola (keep the real subject out of the name)"></label>
                <label>Summary (team only)<textarea name="summary" rows="4" maxlength="5000">{{ old('summary') }}</textarea></label>
            </div>
            <fieldset class="checks"><legend>Team (you are the lead)</legend>
                @foreach($staff as $s)@if($s->id !== auth()->id())<label class="check"><input type="checkbox" name="members[]" value="{{ $s->id }}"> {{ $s->name }} <span class="muted">{{ $s->role->label() }}</span></label>@endif @endforeach
            </fieldset>
        </div>
        <button class="primary">Open investigation</button>
    </form>
</details>
@endif
@if($investigations->isEmpty())
    <div class="panel"><p>No investigations you are part of.</p></div>
@else
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Codename</th><th scope="col">Status</th><th scope="col">Lead</th><th scope="col">Team</th><th scope="col">Evidence</th><th scope="col">Updated</th></tr></thead>
    <tbody>@foreach($investigations as $i)<tr><td><a href="{{ route('admin.investigations.show', $i) }}">{{ $i->codename }}</a></td><td>{{ \App\Models\Investigation::STATUSES[$i->status] }}</td>
        <td>{{ $i->lead?->name ?? '—' }}</td><td>{{ $i->members_count }}</td><td>{{ $i->evidence_count }}</td><td>{{ $i->updated_at->diffForHumans() }}</td></tr>@endforeach</tbody>
</table></div>
@endif
@endsection
