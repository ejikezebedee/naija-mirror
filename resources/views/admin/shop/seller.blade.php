@extends('layouts.admin')
@section('title', 'Your details for invoices')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.papers') }}">Receipts and invoices</a></div><h1>Your details for invoices</h1><p>An invoice is a legal paper. It must say who sells and how tax works for you. The site does not know this and does not guess it. Ask a tax adviser what must be on it.</p></div></div>
@if($missing !== [])<div class="notice"><strong>No invoice is made yet.</strong> Buyers get a payment confirmation, which says that it is not an invoice. Still needed: {{ implode(', ', $missing) }}.</div>
@else<div class="notice">Everything is there. Every sale paid since {{ $since->format('j F Y, H:i') }} (UTC) gets an invoice when the buyer gave a name and an address. An order for a file has none, so it gets a payment confirmation. For an older sale, open the order and press the button there. That works for 13 months after the payment, because the site deletes the address then.</div>@endif
<form class="panel" method="post" action="{{ route('admin.shop.seller.save') }}">@csrf @method('PUT')<h2>What is printed on every invoice</h2>
@foreach(\App\Services\Shop\Finance\Seller::FIELDS as $field => [$name, $needed])
    @if(in_array($field, ['no_tax_note', 'footer'], true))<label>{{ $name }}<textarea name="{{ $field }}" rows="3" maxlength="600">{{ old($field, $details[$field] ?? '') }}</textarea></label>
    @else<label>{{ $name }}@if($needed) (needed)@endif<input name="{{ $field }}" maxlength="160" @if($field === 'email') type="email" @endif value="{{ old($field, $details[$field] ?? '') }}"></label>@endif
@endforeach
    <p class="muted">A sale with tax inside gets an invoice only when your tax number is there. A sale without tax gets one only when the words for it are there. The tax rates are on the page “Delivery and tax”.</p>
    <label class="check"><input type="checkbox" name="confirmed" value="1" @checked(old('confirmed', $missing === []))> These details are right, and I know that they are printed on legal papers (needed)</label>
    <button class="primary">Save</button>
    <p class="muted">A change counts for new papers only. Papers that exist stay as they are.</p></form>
<form class="panel" method="post" action="{{ route('admin.shop.seller.keep') }}">@csrf @method('PUT')<h2>How long papers are kept</h2>
    <p>Payment and refund confirmations are emptied by themselves 13 months after the payment, when the site deletes the address of the order. Only their day and amount stay.</p>
    <p>The law says how long you must keep invoices, credit notes and cancellations, and it differs by country. You decide, with your adviser. While this is empty, they are never deleted, and the privacy page says so. After that time, counted from the end of the year, the site deletes what is on them and keeps only the number, day and amount. That cannot be undone.</p>
    <label>Years (empty = keep all invoices)<input name="years" inputmode="numeric" maxlength="2" value="{{ old('years', $years) }}"></label>
    <button>Save</button></form>
@endsection
