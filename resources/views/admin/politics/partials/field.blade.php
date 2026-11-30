{{-- Required: $field (from Entities), $record (nullable). --}}
@php
    $name = $field['name'];
    $value = old($name, $record?->{$name} ?? ($field['default'] ?? ''));
    if ($value instanceof \DateTimeInterface) { $value = $value->format('Y-m-d'); }
    $wide = in_array($field['kind'], ['textarea', 'url'], true);
@endphp
<div class="{{ $wide ? 'pol-wide' : '' }}">
    <label>{{ $field['label'] }}
        @if(in_array($field['kind'], ['select', 'country', 'party', 'figure', 'institution'], true))
            <select name="{{ $name }}" @if($errors->has($name)) aria-invalid="true" @endif>
                @if($field['kind'] !== 'select')<option value="">{{ ($field['optional'] ?? false) ? 'None' : 'Choose…' }}</option>@endif
                @foreach(\App\Http\Controllers\Admin\Politics\Entities::options($field) as $key => $label)
                    <option value="{{ $key }}" @selected((string) $value === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
        @elseif($field['kind'] === 'textarea')
            <textarea name="{{ $name }}" rows="6" @if($errors->has($name)) aria-invalid="true" @endif>{{ $value }}</textarea>
        @else
            <input name="{{ $name }}" value="{{ $value }}" type="{{ ['url' => 'url', 'date' => 'date', 'number' => 'number'][$field['kind']] ?? 'text' }}" @if($errors->has($name)) aria-invalid="true" @endif>
        @endif
    </label>
    @error($name)<span class="pol-field-error" role="alert">{{ $message }}</span>@enderror
</div>
