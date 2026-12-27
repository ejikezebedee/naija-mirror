@php($date = fn (string $field) => old($field, $discount->$field?->format('Y-m-d\TH:i')))
<label>Name, only for you when it has a code<input name="name" required maxlength="80" value="{{ old('name', $discount->name) }}"></label>
<label>Code the buyer types (empty = it counts by itself, and buyers see the name)<input name="code" maxlength="50" autocomplete="off" value="{{ old('code', $discount->code) }}"></label>
<label>What it does<select name="kind" required>@foreach(\App\Models\ShopDiscount::KINDS as $kind => $text)@continue($kind === 'buy_get' && ! \App\Models\ShopDiscount::hasMore())<option value="{{ $kind }}" @selected(old('kind', $discount->kind) === $kind)>{{ $text }}</option>@endforeach</select></label>
<label>Percent (for “in percent”; for “Buy some” how much cheaper the others are, empty = free)<input type="number" name="percent" min="1" max="100" inputmode="numeric" value="{{ old('percent', $discount->percent) }}"></label>
@if(\App\Models\ShopDiscount::hasMore())<div class="field-pair"><label>Buy this many (only for “Buy some”)<input type="number" name="buy_pieces" min="1" max="20" inputmode="numeric" value="{{ old('buy_pieces', $discount->buy_pieces) }}"></label>
<label>Get this many free or cheaper<input type="number" name="get_pieces" min="1" max="20" inputmode="numeric" value="{{ old('get_pieces', $discount->get_pieces) }}"></label></div>
<p class="muted">The cheapest pieces in the cart are the free ones.</p>@endif
<fieldset class="price-boxes"><legend>Amount (only for “A fixed amount”)</legend>@include('admin.shop.money-boxes', ['name' => 'amounts', 'at' => 'amounts', 'prices' => $discount->amounts ?? []])</fieldset>
<fieldset class="price-boxes"><legend>Only for orders from this price on (optional)</legend>@include('admin.shop.money-boxes', ['name' => 'minimum', 'at' => 'minimum', 'prices' => $discount->minimum ?? []])</fieldset>
<p class="muted">It counts only in the currencies you fill in. Nothing is converted.</p>
<div class="field-pair"><label>From (UTC, optional)<input type="datetime-local" name="starts_at" value="{{ $date('starts_at') }}"></label>
<label>Until (UTC, optional)<input type="datetime-local" name="ends_at" value="{{ $date('ends_at') }}"></label>
<label>How many orders can use it (empty = no limit)<input type="number" name="most" min="1" inputmode="numeric" value="{{ old('most', $discount->most) }}"></label></div>
<label class="check"><input type="checkbox" name="once" value="1" @checked(old('_token') === null ? $discount->once : old('once'))> One order for each email address</label>
<fieldset class="checks"><legend>For which products</legend>
@php($scope = old('scope', $discount->products !== null ? 'some' : ($discount->collections !== null ? 'collections' : 'all')))
<label class="check"><input type="radio" name="scope" value="all" required @checked($scope === 'all')> All products</label>
<label class="check"><input type="radio" name="scope" value="some" @checked($scope === 'some')> Only the products ticked here</label>
<details @if($scope === 'some') open @endif><summary>Products</summary>
@foreach($products as $id => $product)<label class="check"><input type="checkbox" name="products[]" value="{{ $id }}" @checked(in_array($id, array_map('intval', (array) old('products', $discount->products ?? [])), true))> {{ $product }}</label>@endforeach</details>
@if($collections->isNotEmpty())<label class="check"><input type="radio" name="scope" value="collections" @checked($scope === 'collections')> Only the collections ticked here</label>
<details @if($scope === 'collections') open @endif><summary>Collections</summary>
@foreach($collections as $id => $collection)<label class="check"><input type="checkbox" name="collections[]" value="{{ $id }}" @checked(in_array($id, array_map('intval', (array) old('collections', $discount->collections ?? [])), true))> {{ $collection }}</label>@endforeach</details>@endif</fieldset>
@if(\App\Models\ShopDiscount::hasMore())
<label>Only from this many pieces on (optional)<input type="number" name="min_pieces" min="2" max="400" inputmode="numeric" value="{{ old('min_pieces', $discount->min_pieces) }}"></label>
<label>Where the parcel goes<select name="zone"><option value="">Anywhere</option><option value="home" @selected(old('zone', $discount->zone) === 'home')>Only in Nigeria</option><option value="abroad" @selected(old('zone', $discount->zone) === 'abroad')>Only other countries</option></select></label>
<label class="check"><input type="checkbox" name="first_order" value="1" @checked(old('_token') === null ? $discount->first_order : old('first_order'))> Only for a first order (nobody who paid for an order before with the same email address)</label>
<label class="check"><input type="checkbox" name="stacks" value="1" @checked(old('_token') === null ? $discount->stacks : old('stacks'))> It may count together with other discounts that have this tick</label>
<p class="muted">Together they are added up, each worked out from the full price. Products never cost less than nothing.</p>
@endif
<label class="check"><input type="checkbox" name="active" value="1" @checked(old('_token') === null ? $discount->active : old('active'))> It counts now, or from its start on</label>
@error('below_margin')<div class="notice"><p>{{ $message }}</p><label class="check"><input type="checkbox" name="below_margin" value="1"> Sell below my lowest margin all the same</label></div>@enderror
