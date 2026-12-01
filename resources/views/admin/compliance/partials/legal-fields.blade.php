{{-- $m: matter being edited, or null. --}}
<div class="editor-grid">
    <div>
        <label>Type<select name="type">@foreach(\App\Models\LegalMatter::TYPES as $k => $label)<option value="{{ $k }}" @selected(($m?->type ?? old('type')) === $k)>{{ $label }}</option>@endforeach</select></label>
        <label>Title<input name="title" maxlength="250" required value="{{ $m?->title ?? old('title') }}"></label>
        <label>From (person, firm or body)<input name="counterparty" maxlength="200" value="{{ $m?->counterparty ?? old('counterparty') }}"></label>
        <label>Related article<select name="article_id"><option value="">None</option>@foreach($articles as $a)<option value="{{ $a->id }}" @selected((int) ($m?->article_id ?? old('article_id')) === $a->id)>{{ \Illuminate\Support\Str::limit($a->title, 70) }}</option>@endforeach</select></label>
        <label>Received on<input type="date" name="received_on" required value="{{ $m?->received_on?->toDateString() ?? old('received_on', now()->toDateString()) }}"></label>
        <label>Deadline<input type="date" name="deadline_on" value="{{ $m?->deadline_on?->toDateString() ?? old('deadline_on') }}"></label>
    </div>
    <div>
        <label>Responsible<select name="owner_id"><option value="">Nobody yet</option>@foreach($staff as $s)<option value="{{ $s->id }}" @selected((int) ($m?->owner_id ?? old('owner_id')) === $s->id)>{{ $s->name }}</option>@endforeach</select></label>
        <label>Summary<textarea name="summary" rows="4" maxlength="8000">{{ $m?->summary ?? old('summary') }}</textarea></label>
        <label>Outcome<textarea name="outcome" rows="3" maxlength="8000">{{ $m?->outcome ?? old('outcome') }}</textarea></label>
        <label>Document link (https://, in your document store)<input type="url" name="document_url" maxlength="2048" value="{{ $m?->document_url ?? old('document_url') }}"></label>
    </div>
</div>
