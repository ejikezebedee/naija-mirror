{{-- Who carries a parcel. $at = a word that makes the ids of this form its own. --}}
<div class="field-pair"><label>Carrier (optional)<input name="carrier_name" maxlength="80" list="carriers-{{ $at }}" value="{{ $carrier }}"></label>
<datalist id="carriers-{{ $at }}">@foreach((array) \App\Models\Setting::get('shop.carriers', []) as $own)<option value="{{ $own['name'] }}">@endforeach</datalist>
<label>Tracking number (optional)<input name="tracking" maxlength="200" autocomplete="off" value="{{ $tracking }}"></label>
<label>Weight in kg (optional)<input name="weight" inputmode="decimal" maxlength="9" autocomplete="off" value="{{ old('weight', \App\Services\Shop\Shipping\Load::kilos($weight)) }}">@error('weight')<span class="error">{{ $message }}</span>@enderror</label>
@if($paidFor)<label>What the carrier takes from you (optional)<input name="cost" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('cost', $cost?->cost_minor === null ? '' : number_format($cost->cost_minor / 100, 2, '.', '')) }}">@error('cost')<span class="error">{{ $message }}</span>@enderror</label>
<label>Its currency<select name="cost_currency">@foreach(array_reverse(\App\Support\Money::WORLD) as $code => $name)<option value="{{ $code }}" @selected(old('cost_currency', $cost?->cost_currency ?? $order->currency) === $code)>{{ $name }}</option>@endforeach</select></label>@endif</div>
