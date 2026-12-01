@php($selected = $chart?->value_columns ?? [])
<label>Chart title<input name="title" maxlength="200" required value="{{ $chart?->title }}"></label>
<label>Type<select name="type">@foreach(\App\Models\DataChart::TYPES as $k => $t)<option value="{{ $k }}" @selected(($chart?->type ?? 'bar') === $k)>{{ $t['label'] }}</option>@endforeach</select></label>
<label>Labels (rows are named by)<select name="label_column">@foreach($dataset->columns as $i => $column)<option value="{{ $i }}" @selected(($chart?->label_column ?? 0) === $i)>{{ $column }}</option>@endforeach</select></label>
<fieldset class="checks"><legend>Values to show</legend>
    @foreach($dataset->columns as $i => $column)<label class="check"><input type="checkbox" name="value_columns[]" value="{{ $i }}" @checked(in_array($i, $selected, true))> {{ $column }}</label>@endforeach
</fieldset>
<label>Unit (optional, e.g. %, ₦ billion, people)<input name="unit" maxlength="40" value="{{ $chart?->unit }}"></label>
<label>Caption (optional)<input name="caption" maxlength="500" value="{{ $chart?->caption }}"></label>
