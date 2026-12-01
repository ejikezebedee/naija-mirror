@extends('layouts.admin')
@section('title', 'Complaint '.$complaint->reference)
@section('content')
@php($C = \App\Models\Complaint::class)
<div class="admin-heading">
    <div><div class="kicker">Standards / Complaints</div><h1>{{ $complaint->reference }}</h1>
        <p>{{ $C::TYPES[$complaint->type] ?? $complaint->type }} · received {{ $complaint->created_at->format('j M Y, H:i') }} UTC · <strong>{{ $complaint->statusLabel() }}</strong>@if($complaint->isOverdue()) · <span class="trend-down">past the {{ $C::RESPONSE_DAYS }}-day target</span>@endif</p></div>
    <a href="{{ route('admin.complaints') }}">← All complaints</a>
</div>
<div class="editor-grid">
    <section class="panel" aria-labelledby="c-text">
        <h2 id="c-text">The complaint</h2>
        <p>Article: @if($complaint->article)<a href="{{ route('admin.edit', $complaint->article) }}">{{ $complaint->article->title }}</a>@elseif($complaint->article_url){{ $complaint->article_url }}@else none given @endif</p>
        <p class="preserve">{{ $complaint->description }}</p>
        @if($complaint->outcome_sought)<h3>What would put it right</h3><p class="preserve">{{ $complaint->outcome_sought }}</p>@endif
        <p class="muted">From {{ $complaint->name ?? '(removed)' }} · {{ $complaint->email ?? '(removed)' }}</p>
        @if($complaint->decision)
            <h3>Decision: {{ $complaint->statusLabel() }}</h3>
            <p class="preserve">{{ $complaint->decision }}</p>
            <p class="muted">By {{ $complaint->decider?->name ?? '—' }}, {{ $complaint->decided_at?->format('j M Y') }}@if($complaint->correction) · correction linked @endif</p>
        @endif
        @if($complaint->appealed_at)
            <h3>Appeal ({{ $complaint->appealed_at->format('j M Y') }})</h3>
            <p class="preserve">{{ $complaint->appeal_text }}</p>
            @if($complaint->appeal_decision)<p><strong>{{ $C::APPEAL_STATUSES[$complaint->appeal_status] }}</strong> by {{ $complaint->appealDecider?->name }}: <span class="preserve">{{ $complaint->appeal_decision }}</span></p>@endif
        @endif
    </section>
    <div>
        <form class="panel" method="post" action="{{ route('admin.complaints.update', $complaint) }}">
            @csrf @method('put')
            <h2>Handle</h2>
            <label>Article this is about<select name="article_id"><option value="">Unchanged</option>@foreach($articles as $a)<option value="{{ $a->id }}" @selected($complaint->article_id === $a->id)>{{ \Illuminate\Support\Str::limit($a->title, 70) }}</option>@endforeach</select></label>
            <label>Internal note (not sent)<textarea name="internal_note" rows="4" maxlength="5000">{{ $complaint->internal_note }}</textarea></label>
            @if(in_array($complaint->status, ['received', 'investigating'], true))
                <fieldset class="checks"><legend>Decision (emailed to the complainant)</legend>
                    @foreach($C::DECISIONS as $d)<label class="check"><input type="radio" name="status" value="{{ $d }}"> {{ $C::STATUSES[$d] }}</label>@endforeach
                    <label>Explanation<textarea name="decision" rows="6" maxlength="8000"></textarea></label>
                    @if($corrections->isNotEmpty())<label>Correction published on the article<select name="correction_id"><option value="">None</option>@foreach($corrections as $corr)<option value="{{ $corr->id }}">{{ \Illuminate\Support\Str::limit($corr->note, 60) }}</option>@endforeach</select></label>@endif
                </fieldset>
                <div class="filter">
                    @if($complaint->status === 'received')<button name="action" value="investigate">Start investigating</button>@endif
                    <button name="action" value="decide" class="primary">Send decision</button>
                    <button name="action" value="withdraw">Mark withdrawn</button>
                    <button name="action" value="note">Save note only</button>
                </div>
            @elseif($complaint->appeal_status === 'pending')
                <fieldset class="checks"><legend>Appeal decision (by an editor other than {{ $complaint->decider?->name ?? 'the original decider' }})</legend>
                    <label class="check"><input type="radio" name="appeal_status" value="allowed"> Appeal allowed (the decision changes)</label>
                    <label class="check"><input type="radio" name="appeal_status" value="dismissed"> Appeal dismissed (the decision stands)</label>
                    <label>Explanation<textarea name="appeal_decision" rows="6" maxlength="8000"></textarea></label>
                </fieldset>
                <div class="filter"><button name="action" value="appeal" class="primary">Send appeal decision</button><button name="action" value="note">Save note only</button></div>
            @else
                <button name="action" value="note">Save note</button>
            @endif
        </form>
    </div>
</div>
@endsection
