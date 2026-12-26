@extends('layouts.admin')
@section('title', 'Write to the buyer')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.order', $order) }}">Order {{ $order->number() }}</a></div><h1>Write to the buyer</h1><p>It goes to {{ $order->email }}.{{ $return ? ' It is about return '.$return->number.'.' : '' }}</p></div></div>
<form class="panel" method="post" action="{{ route('admin.shop.tickets.store', $order) }}" enctype="multipart/form-data" data-once>@csrf
    <input type="hidden" name="form" value="{{ old('form', $form) }}">@if($return)<input type="hidden" name="return" value="{{ $return->id }}">@endif
    <label>What it is about<input name="subject" required minlength="3" maxlength="160" value="{{ old('subject') }}"></label>
    <label>Your words<textarea name="message" rows="7" maxlength="5000" required>{{ old('message') }}</textarea></label>
    <label>Photos (optional)<input name="photos[]" type="file" multiple accept="image/jpeg,image/png,image/webp"></label>
    <button class="primary">Send</button>
</form>
@endsection
