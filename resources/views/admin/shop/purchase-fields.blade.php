    <div class="field-pair">
        <label>Supplier<select name="supplier" required><option value="">Choose</option>@foreach($suppliers as $s)<option value="{{ $s->id }}" @selected((int) old('supplier', $purchase->supplier_id ?? 0) === $s->id)>{{ $s->name }}</option>@endforeach</select></label>
        <label>You pay in<select name="currency" required><option value="">Choose</option>@foreach(\App\Support\Money::CURRENCIES as $code => $sign)<option value="{{ $code }}" @selected(old('currency', $purchase->currency ?? '') === $code)>{{ $code }} ({{ $sign }})</option>@endforeach</select></label>
        <label>Delivery cost (optional)<input name="delivery" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('delivery', isset($purchase->delivery_minor) ? number_format($purchase->delivery_minor / 100, 2, '.', '') : '') }}"></label>
        <label>They said it comes on (optional)<input type="date" name="expected_on" value="{{ old('expected_on', ($purchase->expected_on ?? null)?->toDateString()) }}"></label>
    </div>
    <label>Note (optional)<input name="note" maxlength="1000" value="{{ old('note', $purchase->note ?? '') }}"></label>
