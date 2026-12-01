@extends('layouts.admin')
@section('title', $investigation->codename)
@section('content')
@php($I = $investigation)
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Investigations · restricted</div><h1>{{ $I->codename }}</h1>
        <p><span class="pill">{{ \App\Models\Investigation::STATUSES[$I->status] }}</span> Lead: {{ $I->lead?->name ?? '—' }} · Team: {{ $I->members->pluck('name')->join(', ') }}@if($I->article && auth()->user()->can('view', $I->article)) · Story: <a href="{{ route('admin.edit', $I->article) }}">{{ $I->article->title }}</a>@endif</p></div>
    <a href="{{ route('admin.investigations') }}">← All investigations</a>
</div>

<div class="editor-grid">
    <div>
        @if($I->summary)<section class="panel"><h2>Summary</h2><p class="preserve">{{ $I->summary }}</p></section>@endif

        <section class="panel" aria-labelledby="inv-evidence">
            <h2 id="inv-evidence">Evidence ({{ $I->evidence->count() }})</h2>
            @forelse($I->evidence as $e)
                <div class="inv-evidence">
                    <p><strong>{{ $e->title }}</strong> <span class="pill">{{ \App\Models\InvestigationEvidence::KINDS[$e->kind] ?? $e->kind }}</span>
                        <span class="muted">· {{ $e->adder?->name ?? '—' }}, {{ $e->created_at->format('j M Y H:i') }}</span></p>
                    @if($e->description)<p class="preserve">{{ $e->description }}</p>@endif
                    <div class="filter">
                        @if($e->file_path)<a href="{{ route('admin.investigations.download', [$I, $e]) }}">Download {{ $e->file_name }} ({{ number_format($e->size / 1024, 0) }} KB)</a> <span class="muted">sha256 {{ substr((string) $e->sha256, 0, 12) }}…</span>@endif
                        @if($e->reference_url)<a href="{{ $e->reference_url }}" rel="noopener noreferrer" target="_blank">Public link ↗</a>@endif
                        @if(filled($e->getRawOriginal('source_ref')))<form method="post" action="{{ route('admin.investigations.reveal', [$I, $e]) }}" class="inline-form">@csrf<button type="submit" class="link-button">Reveal confidential source (recorded)</button></form>@endif
                    </div>
                </div>
            @empty
                <p class="muted">No evidence yet.</p>
            @endforelse
            <details><summary><strong>Add evidence</strong></summary>
                <form method="post" action="{{ route('admin.investigations.evidence', $I) }}" enctype="multipart/form-data">
                    @csrf
                    <label>What is it?<input name="title" maxlength="250" required></label>
                    <label>Kind<select name="kind">@foreach(\App\Models\InvestigationEvidence::KINDS as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></label>
                    <label>Description<textarea name="description" rows="3" maxlength="10000"></textarea></label>
                    <label>File (optional, up to 15 MB: PDF, Word, Excel, CSV, text, image, audio, MP4; stored encrypted)<input type="file" name="file"></label>
                    <label>Public link (optional)<input type="url" name="reference_url" maxlength="2048"></label>
                    <label>Confidential source reference (optional: who, how to reach them; encrypted, hidden until revealed)<textarea name="source_ref" rows="2" maxlength="2000" autocomplete="off"></textarea></label>
                    <button class="primary">Add evidence</button>
                </form>
            </details>
        </section>
    </div>
    <div>
        <section class="panel" aria-labelledby="inv-log">
            <h2 id="inv-log">Log</h2>
            <form method="post" action="{{ route('admin.investigations.note', $I) }}">@csrf<label class="sr" for="note-body">New note</label><textarea id="note-body" name="body" rows="3" maxlength="10000" required placeholder="What happened, who was contacted, what is next"></textarea><button>Add to log</button></form>
            <p class="muted">Entries cannot be edited or deleted.</p>
            <ul class="plain-list">@foreach($I->notes as $n)<li><span class="muted">{{ $n->created_at->format('j M Y H:i') }} · {{ $n->author?->name ?? '—' }}</span><br><span class="preserve">{{ $n->body }}</span></li>@endforeach</ul>
        </section>
        @if($canManage)
        <details class="panel"><summary><strong>Manage (lead and owner)</strong></summary>
            <form method="post" action="{{ route('admin.investigations.update', $I) }}">
                @csrf @method('put')
                <label>Codename<input name="codename" maxlength="120" required value="{{ $I->codename }}"></label>
                <label>Summary<textarea name="summary" rows="3" maxlength="5000">{{ $I->summary }}</textarea></label>
                <label>Status<select name="status">@foreach(\App\Models\Investigation::STATUSES as $k => $label)<option value="{{ $k }}" @selected($I->status === $k)>{{ $label }}</option>@endforeach</select></label>
                <label>Lead<select name="lead_id">@foreach($staff as $s)<option value="{{ $s->id }}" @selected($I->lead_id === $s->id)>{{ $s->name }}</option>@endforeach</select></label>
                <label>Resulting story<select name="article_id"><option value="">None yet</option>@foreach($articles as $a)<option value="{{ $a->id }}" @selected($I->article_id === $a->id)>{{ \Illuminate\Support\Str::limit($a->title, 60) }}</option>@endforeach</select></label>
                <fieldset class="checks"><legend>Team</legend>
                    @foreach($staff as $s)<label class="check"><input type="checkbox" name="members[]" value="{{ $s->id }}" @checked($I->members->contains('id', $s->id))> {{ $s->name }} <span class="muted">{{ $s->role->label() }}</span></label>@endforeach
                </fieldset>
                <button>Save</button>
            </form>
        </details>
        @endif
    </div>
</div>
@endsection
