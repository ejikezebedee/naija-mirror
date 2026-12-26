{{-- A new address, or one that is changed. $a = the App\Models\CustomerAddress, or null. The errors belong to the form that was sent. --}}
@php([$id, $mine] = ['ad'.($a?->id), old('editing', '') === (string) $a?->id])
@php($form = \App\Support\AddressFormat::form())
@php($in = (string) ($mine ? old('country') : $a?->address['country'] ?? ''))
<form method="post" action="{{ $a ? route('reader.address.change', $a) : route('reader.addresses') }}">
    @csrf @if($a)@method('PUT')@endif
    <input type="hidden" name="editing" value="{{ $a?->id }}">
    @foreach(['name' => ['Full name', 'name', true], 'country' => ['Country', 'country', true], 'street' => ['Street address', 'street-address', true], 'city' => ['Town or city', 'address-level2', true], 'region' => ['State or region', 'address-level1', false], 'postcode' => ['Postcode', 'postal-code', false], 'phone' => ['Phone, so the courier can reach you', 'tel', true]] as $field => [$label, $fill, $needed])
    @php([$wrong, $value] = $mine ? [$errors->account->first($field), old($field)] : ['', $a?->address[$field] ?? ''])
    @php($needed = $needed || in_array($in, $form[$field] ?? [], true))
    <label for="{{ $id }}-{{ $field }}">{{ $label }}@if(isset($form[$field])) <span data-optional @if($needed) hidden @endif>(optional)</span>@endif</label>
    @if($field === 'country')<select id="{{ $id }}-country" name="country" required autocomplete="country" data-address="{{ json_encode($form) }}" @if($wrong) aria-invalid="true" aria-describedby="{{ $id }}-country-wrong" @endif><option value="">Choose</option>@foreach(\App\Support\Shop::countries() as $code => $country)<option value="{{ $code }}" @selected($value === $code)>{{ $country }}</option>@endforeach</select>
    @else<input id="{{ $id }}-{{ $field }}" name="{{ $field }}" type="{{ $field === 'phone' ? 'tel' : 'text' }}" maxlength="120" autocomplete="{{ $fill }}" value="{{ $value }}" @if($field === 'postcode') placeholder="{{ $form['examples'][$in] ?? '' }}" @endif @required($needed) @if($wrong) aria-invalid="true" aria-describedby="{{ $id }}-{{ $field }}-wrong" @endif>@endif
    @if($wrong)<p class="error" id="{{ $id }}-{{ $field }}-wrong">{{ $wrong }}</p>@endif
    @endforeach
    @unless($a)<label class="check"><input type="checkbox" name="default" value="1" @checked($mine && old('default'))> Make this my usual address</label>@endunless
    <button type="submit">Save address</button>
</form>
