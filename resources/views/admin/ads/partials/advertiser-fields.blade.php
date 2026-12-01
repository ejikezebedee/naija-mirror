{{-- $a: advertiser being edited, or null. Business contact details only. --}}
<div class="editor-grid">
    <div>
        <label>Name<input name="name" maxlength="160" required value="{{ $a ? $a->name : old('name') }}"></label>
        <label>Contact person<input name="contact_name" maxlength="120" value="{{ $a ? $a->contact_name : old('contact_name') }}"></label>
        <label>Contact email<input type="email" name="contact_email" maxlength="190" value="{{ $a ? $a->contact_email : old('contact_email') }}"></label>
        <label>Contact phone<input name="contact_phone" maxlength="40" value="{{ $a ? $a->contact_phone : old('contact_phone') }}"></label>
    </div>
    <div>
        <label>Billing address (shown on invoices)<textarea name="billing_address" rows="3" maxlength="1000">{{ $a ? $a->billing_address : old('billing_address') }}</textarea></label>
        <label>Notes<textarea name="notes" rows="3" maxlength="2000">{{ $a ? $a->notes : old('notes') }}</textarea></label>
    </div>
</div>
