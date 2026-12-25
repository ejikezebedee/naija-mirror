<details class="bill-to" @if($errors->has('billing.*') || array_filter((array) old('billing'))) open @endif><summary>Bill a company, or another address (optional)</summary>
@foreach(['company' => ['Company', 'billing organization'], 'tax_number' => ['Tax number, like a VAT ID or TIN', 'off'], 'street' => ['Street address', 'billing street-address'], 'city' => ['Town or city', 'billing address-level2'], 'region' => ['State or region', 'billing address-level1'], 'postcode' => ['Postcode', 'billing postal-code']] as $field => [$label, $auto])
<label for="bill-{{ $field }}">{{ $label }}</label><input id="bill-{{ $field }}" name="billing[{{ $field }}]" maxlength="{{ $field === 'tax_number' ? 30 : 120 }}" autocomplete="{{ $auto }}" value="{{ old('billing.'.$field) }}">
@endforeach
<label for="bill-country">Country</label><select id="bill-country" name="billing[country]" autocomplete="billing country"><option value="">Choose</option>@foreach(\App\Support\Shop::allCountries() as $code => $country)<option value="{{ $code }}" @selected(old('billing.country') === $code)>{{ $country }}</option>@endforeach</select>
</details>
