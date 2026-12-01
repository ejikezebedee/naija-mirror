{{-- Fields shared by "new assignment" and "edit assignment". $a is the assignment being edited, or null. --}}
<div class="editor-grid">
    <div>
        <label>What is the job?<input name="title" maxlength="200" required value="{{ $a ? $a->title : old('title') }}" placeholder="e.g. Cover the INEC briefing on voter registration"></label>
        <label>Brief (optional)<textarea name="brief" rows="4" maxlength="5000" placeholder="Angle, sources to call, length, pictures needed …">{{ $a ? $a->brief : old('brief') }}</textarea></label>
    </div>
    <div>
        <label>Type<select name="type">@foreach(\App\Models\Assignment::TYPES as $value => $label)<option value="{{ $value }}" @selected(($a ? $a->type : old('type', 'story')) === $value)>{{ $label }}</option>@endforeach</select></label>
        <label>Give it to<select name="assignee_id"><option value="">Nobody yet</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected((int) ($a ? $a->assignee_id : old('assignee_id')) === $person->id)>{{ $person->name }} ({{ $person->role->label() }})</option>@endforeach</select></label>
        <label>Desk<select name="desk_id">
            @if(auth()->user()->canAccess('newsroom.manage'))<option value="">No desk</option>@endif
            @foreach($managedDesks as $d)<option value="{{ $d->id }}" @selected((int) ($a ? $a->desk_id : old('desk_id')) === $d->id)>{{ $d->name }}</option>@endforeach
        </select></label>
        <label>Deadline (UTC)<input type="datetime-local" name="due_at" value="{{ $a?->due_at?->format('Y-m-d\TH:i') ?? old('due_at') }}"></label>
        <label>Priority<select name="priority">@foreach(\App\Models\Assignment::PRIORITIES as $value => $label)<option value="{{ $value }}" @selected(($a ? $a->priority : old('priority', 'normal')) === $value)>{{ $label }}</option>@endforeach</select></label>
    </div>
</div>
