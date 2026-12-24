    <div class="field-pair">
        <label>Name<input name="name" required maxlength="120" value="{{ old('name', $supplier->name) }}"></label>
        <label>Person to ask for (optional)<input name="contact" maxlength="200" value="{{ old('contact', $supplier->contact) }}"></label>
        <label>Email (optional)<input type="email" name="email" maxlength="255" value="{{ old('email', $supplier->email) }}"></label>
        <label>Phone (optional)<input type="tel" name="phone" maxlength="60" value="{{ old('phone', $supplier->phone) }}"></label>
        <label>Website (optional)<input type="url" name="website" maxlength="300" placeholder="https://" value="{{ old('website', $supplier->website) }}"></label>
        <label>Days they need to deliver (optional)<input type="number" name="lead_days" min="0" max="730" inputmode="numeric" value="{{ old('lead_days', $supplier->lead_days) }}"></label>
    </div>
    <label>Note (optional)<textarea name="note" rows="3" maxlength="1000">{{ old('note', $supplier->note) }}</textarea></label>
