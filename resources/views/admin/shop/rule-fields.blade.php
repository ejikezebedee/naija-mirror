{{-- The boxes of one rule. What does not belong to the chosen event is not used. --}}
@php($steps = (array) old('steps', $rule->steps))
@php($o = $rule->options)
<label>Name<input name="name" maxlength="80" required value="{{ old('name', $rule->name) }}">@error('name')<span class="error">{{ $message }}</span>@enderror</label>
<label>When this happens<select name="event" required>@foreach(\App\Services\Shop\Rules\RuleEvent::cases() as $event)<option value="{{ $event->value }}" @selected(old('event', $rule->exists ? $rule->event->value : 'paid') === $event->value)>{{ $event->label() }}</option>@endforeach</select>@error('event')<span class="error">{{ $message }}</span>@enderror</label>
<fieldset class="checks"><legend>Do this</legend>
@foreach(\App\Services\Shop\Rules\RuleStep::cases() as $step)<label class="check"><input type="checkbox" name="steps[]" value="{{ $step->value }}" @checked(in_array($step->value, $steps, true))> {{ $step->label() }}</label>@endforeach
@error('steps')<span class="error">{{ $message }}</span>@enderror</fieldset>
<label>The tag, when you chose one<input name="tag" maxlength="40" value="{{ old('tag', $o['tag'] ?? '') }}">@error('tag')<span class="error">{{ $message }}</span>@enderror</label>
<details @if(array_diff(array_keys($o), ['tag']) !== [] || $errors->hasAny(['least', 'currency', 'product', 'days', 'hours'])) open @endif><summary>Only when… (for some events)</summary>
    <p><strong>An order is paid</strong> (all optional)</p>
    <div class="field-pair"><label>The order is at least<input name="least" inputmode="decimal" value="{{ old('least', isset($o['least']) ? number_format($o['least'] / 100, 2, '.', '') : '') }}">@error('least')<span class="error">{{ $message }}</span>@enderror</label>
    <label>In<select name="currency"><option value="">Choose</option>@foreach($currencies as $code)<option @selected(old('currency', $o['currency'] ?? '') === $code)>{{ $code }}</option>@endforeach</select>@error('currency')<span class="error">{{ $message }}</span>@enderror</label></div>
    <label>It has this product<select name="product"><option value="">Any product</option>@foreach($products as $id => $name)<option value="{{ $id }}" @selected((int) old('product', $o['product'] ?? 0) === $id)>{{ $name }}</option>@endforeach</select></label>
    <label class="check"><input type="checkbox" name="first" value="1" @checked(old('first', $o['first'] ?? false))> It is the buyer’s first order</label>
    <p><strong>A paid order is not sent after some days</strong></p>
    <label>After how many days<input type="number" name="days" min="1" max="60" value="{{ old('days', $o['days'] ?? '') }}">@error('days')<span class="error">{{ $message }}</span>@enderror</label>
    <p><strong>A buyer’s message waits for an answer</strong></p>
    <label>After how many hours<input type="number" name="hours" min="1" max="720" value="{{ old('hours', $o['hours'] ?? '') }}">@error('hours')<span class="error">{{ $message }}</span>@enderror</label>
</details>
