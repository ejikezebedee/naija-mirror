<div class="field-pair">
    <label>How it is made (optional)<select name="method"><option value="">Not chosen</option>@foreach(\App\Models\ProductionJob::METHODS as $key => $name)<option value="{{ $key }}" @selected(old('method', $of->method) === $key)>{{ $name }}</option>@endforeach</select></label>
    <label>What it is printed on, like the plain shirt you buy (optional)<input name="blank" maxlength="160" value="{{ old('blank', $of->blank) }}"></label>
    <label>Colour (optional)<input name="colour" maxlength="60" value="{{ old('colour', $of->colour) }}"></label>
    <label>Neck label (optional)<input name="neck_label" maxlength="160" value="{{ old('neck_label', $of->neck_label) }}"></label>
    <label>Packing (optional)<input name="packaging" maxlength="160" value="{{ old('packaging', $of->packaging) }}"></label>
</div>
<label>Note for whoever makes it (optional)<textarea name="note" rows="3" maxlength="1000">{{ old('note', $of->note) }}</textarea></label>
