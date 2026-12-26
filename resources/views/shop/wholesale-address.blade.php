{{-- Where the pieces go. $address = the usual address of the person. --}}
@php($states = \App\Services\Shop\Shipping\Zones::hasStates())
@php($form = \App\Support\AddressFormat::form())
@php($in = (string) old('country', $address['country'] ?? ''))
@foreach(['name' => ['Full name', 'name', true], 'country' => ['Country', 'country', true], 'street' => ['Street address', 'street-address', true], 'city' => ['Town or city', 'address-level2', true], 'region' => [$states ? 'State or region (in Nigeria, the delivery price depends on it)' : 'State or region', 'address-level1', false], 'postcode' => ['Postcode', 'postal-code', false], 'phone' => ['Phone, so the courier can reach you', 'tel', true]] as $field => [$label, $fill, $needed])
@php($needed = $needed || in_array($in, $form[$field] ?? [], true))
<label for="wa-{{ $field }}">{{ $label }}@if(isset($form[$field])) <span data-optional @if($needed) hidden @endif>(optional)</span>@endif</label>
@if($field === 'country')<select id="wa-country" name="country" required autocomplete="country" data-address="{{ json_encode($form) }}"><option value="">Choose</option>@foreach(\App\Support\Shop::countries() as $code => $country)<option value="{{ $code }}" @selected(old('country', $address['country'] ?? '') === $code)>{{ $country }}</option>@endforeach</select>
@else<input id="wa-{{ $field }}" name="{{ $field }}" type="{{ $field === 'phone' ? 'tel' : 'text' }}" maxlength="120" autocomplete="{{ $fill }}" value="{{ old($field, $address[$field] ?? '') }}" @if($field === 'postcode') placeholder="{{ $form['examples'][$in] ?? '' }}" @endif @required($needed)>@endif
@endforeach
<input type="hidden" name="language" value="" data-language>
<label for="wa-po">Your own number for this order (optional)</label><input id="wa-po" name="po_number" maxlength="60" autocomplete="off" value="{{ old('po_number') }}">
