{{-- Part of an order's page: cancelling it before anything left. $order. --}}
@php($no = \App\Services\Shop\Returns\Returns::whyNotCancel($order))
@if($no === null || $errors->has('cancel'))
<details class="panel" @if($errors->hasAny(['cancel', 'reason', 'sure'])) open @endif><summary>Cancel this order</summary>
    @error('cancel')<p class="error">{{ $message }}</p>@enderror
    @if($no === null)
    <p>Nothing of it is sent, the pieces can be sold to others again, and the buyer gets an email. {{ \App\Services\Shop\Payments\Refunds::on() ? 'The refund of the whole amount is written down. Money moves only when somebody presses the button for it on this page.' : 'No money moves from here: after this you give it back in your Paystack account and write it down.' }}</p>
    <form method="post" action="{{ route('admin.shop.order.cancel', $order) }}" data-once>@csrf
        <label>Why<select name="reason" required><option value="">Choose</option>@foreach(\App\Models\ShopReturn::BY_SHOP as $key => $label)<option value="{{ $key }}" @selected(old('reason') === $key)>{{ $label }}</option>@endforeach</select></label>
        <label>Words for the buyer (optional)<textarea name="answer" rows="3" maxlength="2000">{{ old('answer') }}</textarea></label>
        <label class="check"><input type="checkbox" name="sure" value="1" required> I want to cancel the whole order. This cannot be undone.</label>
        <button>Cancel the order and tell the buyer</button>
    </form>
    @endif
</details>
@endif
