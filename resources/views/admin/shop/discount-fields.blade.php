@php($date = fn (string $field) => old($field, $discount->$field?->format('Y-m-d\TH:i')))
<label>Name, only for you when it has a code<input name="name" required maxlength="80" value="{{ old('name', $discount->name) }}"></label>
<label>Code the buyer types (empty = it counts by itself, and buyers see the name)<input name="code" maxlength="50" autocomplete="off" value="{{ old('code', $discount->code) }}"></label>
<label>What it does<select name="kind" required>@foreach(\App\Models\ShopDiscount::KINDS as $kind => $text)<option value="{{ $kind }}" @selected(old('kind', $discount->kind) === $kind)>{{ $text }}</option>@endforeach</select></label>
<label>Percent (only for “in percent”)<input type="number" name="percent" min="1" max="100" inputmode="numeric" value="{{ old('percent', $discount->percent) }}"></label>
<fieldset class="price-boxes"><legend>Amount (only for “A fixed amount”)</legend>@include('admin.shop.money-boxes', ['name' => 'amounts', 'at' => 'amounts', 'prices' => $discount->amounts ?? []])</fieldset>
<fieldset class="price-boxes"><legend>Only for orders from this price on (optional)</legend>@include('admin.shop.money-boxes', ['name' => 'minimum', 'at' => 'minimum', 'prices' => $discount->minimum ?? []])</fieldset>
<p class="muted">It counts only in the currencies you fill in. Nothing is converted.</p>
<div class="field-pair"><label>From (UTC, optional)<input type="datetime-local" name="starts_at" value="{{ $date('starts_at') }}"></label>
<label>Until (UTC, optional)<input type="datetime-local" name="ends_at" value="{{ $date('ends_at') }}"></label>
<label>How many orders can use it (empty = no limit)<input type="number" name="most" min="1" inputmode="numeric" value="{{ old('most', $discount->most) }}"></label></div>
<label class="check"><input type="checkbox" name="once" value="1" @checked(old('_token') === null ? $discount->once : old('once'))> One order for each email address</label>
<fieldset class="checks"><legend>For which products</legend>
@php($scope = old('scope', $discount->products === null ? 'all' : 'some'))
<label class="check"><input type="radio" name="scope" value="all" required @checked($scope === 'all')> All products</label>
<label class="check"><input type="radio" name="scope" value="some" @checked($scope === 'some')> Only the products ticked here</label>
<details @if($scope === 'some') open @endif><summary>Products</summary>
@foreach($products as $id => $product)<label class="check"><input type="checkbox" name="products[]" value="{{ $id }}" @checked(in_array($id, array_map('intval', (array) old('products', $discount->products ?? [])), true))> {{ $product }}</label>@endforeach</details></fieldset>
<label class="check"><input type="checkbox" name="active" value="1" @checked(old('_token') === null ? $discount->active : old('active'))> It counts now, or from its start on</label>
