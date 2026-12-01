{{-- Fields shared by "new desk" and "edit desk". $desk is the desk being edited, or null. --}}
@php($chosenSections = $desk ? $desk->categories->pluck('id')->all() : array_map('intval', old('categories', [])))
@php($chosenMembers = $desk ? $desk->members->pluck('id')->all() : array_map('intval', old('members', [])))
@php($chosenLeads = $desk ? $desk->members->filter(fn ($m) => $m->pivot->is_lead)->pluck('id')->all() : array_map('intval', old('leads', [])))
<div class="editor-grid">
    <div>
        <label>Name<input name="name" maxlength="80" required value="{{ $desk ? $desk->name : old('name') }}" placeholder="e.g. Politics desk"></label>
        <label>Description (optional)<input name="description" maxlength="300" value="{{ $desk ? $desk->description : old('description') }}"></label>
        <fieldset class="checks">
            <legend>Sections this desk covers</legend>
            @foreach($categories as $category)
                <label class="check"><input type="checkbox" name="categories[]" value="{{ $category->id }}" @checked(in_array($category->id, $chosenSections, true))> {{ $category->parent ? $category->parent->name.' › ' : '' }}{{ $category->name }}</label>
            @endforeach
        </fieldset>
    </div>
    <fieldset class="checks">
        <legend>People (tick "lead" for the desk's editor)</legend>
        @foreach($staff as $person)
            <div class="check-row">
                <label class="check"><input type="checkbox" name="members[]" value="{{ $person->id }}" @checked(in_array($person->id, $chosenMembers, true))> {{ $person->name }} <span class="muted">{{ $person->role->label() }}</span></label>
                <label class="check muted"><input type="checkbox" name="leads[]" value="{{ $person->id }}" @checked(in_array($person->id, $chosenLeads, true))> lead</label>
            </div>
        @endforeach
    </fieldset>
</div>
