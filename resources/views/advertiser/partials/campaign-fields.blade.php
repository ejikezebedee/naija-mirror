{{-- Booking fields an advertiser may set. Price, weight and per-reader limits are set by our advertising team. --}}
<div class="editor-grid">
    <div>
        <label>Campaign name<input name="name" maxlength="160" required value="{{ old('name', $campaign->name) }}" @disabled(! $editable)></label>
        <label>Starts (UTC; empty = as soon as it is approved)<input type="datetime-local" name="starts_at" value="{{ old('starts_at', $campaign->starts_at?->format('Y-m-d\TH:i')) }}" @disabled(! $editable)></label>
        <label>Ends (UTC; empty = until the budget is used or you end it)<input type="datetime-local" name="ends_at" value="{{ old('ends_at', $campaign->ends_at?->format('Y-m-d\TH:i')) }}" @disabled(! $editable)></label>
        <label>Budget (naira): the most this campaign may cost. Adverts stop when it is reached.<input type="number" name="budget_naira" min="1" step="0.01" required value="{{ old('budget_naira', $campaign->budget_kobo !== null ? $campaign->budget_kobo / 100 : '') }}" @disabled(! $editable)></label>
        <label>Most impressions per day (optional)<input type="number" name="daily_cap" min="1" value="{{ old('daily_cap', $campaign->daily_cap) }}" @disabled(! $editable)></label>
    </div>
    <div>
        <fieldset class="checks"><legend>Places on the site (none ticked = all)</legend>
            @foreach($places as $key => $label)<label class="check"><input type="checkbox" name="placements[]" value="{{ $key }}" @checked(in_array($key, old('placements', $campaign->placements ?? []), true)) @disabled(! $editable)> {{ $label }} <span class="muted">(sizes {{ implode(', ', $slotSizes[$key]) }})</span></label>@endforeach
        </fieldset>
        <fieldset class="checks"><legend>Only next to these sections (optional; none ticked = all sections)</legend>
            @foreach($sections as $s)<label class="check"><input type="checkbox" name="section_ids[]" value="{{ $s->id }}" @checked(in_array($s->id, array_map('intval', old('section_ids', $campaign->section_ids ?? [])), true)) @disabled(! $editable)> {{ $s->parent ? $s->parent->name.' › ' : '' }}{{ $s->name }}</label>@endforeach
        </fieldset>
    </div>
</div>
<label>Notes for our advertising team (order number, what you are promoting)<textarea name="advertiser_notes" rows="2" maxlength="3000" @disabled(! $editable)>{{ old('advertiser_notes', $campaign->advertiser_notes) }}</textarea></label>
