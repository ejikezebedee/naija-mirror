{{-- Required: $result (nullable ElectionResult). Shared by the add form and the edit page. --}}
@php
    $v = fn (string $key, $fallback = '') => old($key, $result?->{$key} ?? $fallback);
    $date = fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
    $parties = \App\Models\PoliticalParty::query()->orderBy('name')->pluck('name', 'id');
    $figures = \App\Models\PoliticalFigure::query()->orderBy('name')->pluck('name', 'id');
@endphp
<div class="pol-form-grid">
    <label>Candidate name<input name="candidate_name" value="{{ $v('candidate_name') }}" maxlength="200" required></label>
    <label>Constituency<input name="constituency" value="{{ $v('constituency', 'Overall') }}" maxlength="160"></label>
    <label>Party<select name="party_id"><option value="">None</option>@foreach($parties as $id => $name)<option value="{{ $id }}" @selected((string) $v('party_id') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
    <label>Person record<select name="figure_id"><option value="">None</option>@foreach($figures as $id => $name)<option value="{{ $id }}" @selected((string) $v('figure_id') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
    <label>Votes<input type="number" name="votes" min="0" value="{{ $v('votes') }}"></label>
    <label>Vote share (%)<input type="number" name="vote_share" min="0" max="100" step="0.001" value="{{ $v('vote_share') }}"></label>
    <label>Status of this figure
        <select name="result_status">@foreach(\App\Models\ElectionResult::STATUSES as $key => $label)<option value="{{ $key }}" @selected($v('result_status', 'provisional') === $key)>{{ $label }}</option>@endforeach</select>
    </label>
    <label>Declared on<input type="date" name="declared_at" value="{{ $date($v('declared_at')) }}"></label>
    <label>Source name<input name="source_name" value="{{ $v('source_name') }}" maxlength="200" required></label>
    <label>Source link<input type="url" name="source_url" value="{{ $v('source_url') }}" maxlength="2048"></label>
    <label>Retrieved on<input type="date" name="retrieved_at" value="{{ $date($v('retrieved_at')) }}" required></label>
    <label class="check"><input type="checkbox" name="is_winner" value="1" @checked((bool) $v('is_winner', false))> Declared winner</label>
</div>
