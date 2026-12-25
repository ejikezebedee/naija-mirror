{{-- Inside the form of a supplier: what milestone 12 added. --}}
@php($countries = \App\Support\Shop::allCountries())
@php($to = old('ships_to', $supplier->ships_to))
    <h3>Where they are and what they can do</h3>
    <div class="field-pair">
        <label>Country (optional)<select name="country"><option value="">Not written down</option>@foreach($countries as $code => $name)<option value="{{ $code }}" @selected(old('country', $supplier->country) === $code)>{{ $name }}</option>@endforeach</select></label>
        <label>Countries they send to, two letters each, like NG, GH (optional)<input name="ships_to" maxlength="1200" autocapitalize="characters" value="{{ is_array($to) ? implode(', ', $to) : $to }}"></label>
        <label>Days they need to make it (optional)<input type="number" name="make_days" min="0" max="730" inputmode="numeric" value="{{ old('make_days', $supplier->make_days) }}"></label>
        <label>Pieces they can make in a week (optional)<input type="number" name="week_pieces" min="0" inputmode="numeric" value="{{ old('week_pieces', $supplier->week_pieces) }}"></label>
    </div>
    <label>What you know about their quality (optional)<textarea name="quality_note" rows="2" maxlength="1000">{{ old('quality_note', $supplier->quality_note) }}</textarea></label>
    <h3>Agreement</h3>
    <div class="field-pair">
        <label>Agreement<select name="agreement">@foreach(\App\Models\Supplier::AGREEMENTS as $key => $name)<option value="{{ $key }}" @selected(old('agreement', $supplier->agreement) === $key)>{{ $name }}</option>@endforeach</select></label>
        <label>Since (optional)<input type="date" name="agreement_on" value="{{ old('agreement_on', $supplier->agreement_on?->toDateString()) }}"></label>
        <label>Until (optional)<input type="date" name="agreement_until" value="{{ old('agreement_until', $supplier->agreement_until?->toDateString()) }}"></label>
    </div>
    <label class="check"><input type="checkbox" name="checked" value="1" @checked(old('checked', $supplier->checked_at !== null))> I checked that this company is real{{ $supplier->checked_at ? ' (since '.$supplier->checked_at->format('j F Y').')' : '' }}</label>
    <label>How you checked it (optional)<input name="check_note" maxlength="300" value="{{ old('check_note', $supplier->check_note) }}"></label>
    <fieldset class="supply-line"><legend>How orders reach them</legend>
    @foreach(\App\Services\Shop\Suppliers\Channels::all() as $channel)<label class="check"><input type="radio" name="channel" value="{{ $channel->key() }}" @checked(old('channel', $supplier->channel ?? 'hand') === $channel->key()) @disabled($channel->needs() !== null)> {{ $channel->label() }}</label>@if($channel->needs())<p class="muted">Closed. {{ $channel->needs() }}</p>@endif @endforeach</fieldset>
    <label class="check"><input type="checkbox" name="paused" value="1" @checked(old('paused', $supplier->paused_at !== null))> Paused: no new supplier orders to them for now</label>
    <label>Why paused (optional)<input name="pause_note" maxlength="300" value="{{ old('pause_note', $supplier->pause_note) }}"></label>
