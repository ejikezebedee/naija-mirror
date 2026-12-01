@extends('layouts.admin')
@section('title', 'Invoice '.$invoice->number)
@section('content')
@php($M = \App\Models\AdInvoice::class)
@php($publisher = \App\Models\Setting::get('publisher.legal_name') ?: config('app.name'))
<div class="admin-heading no-print">
    <div><div class="kicker">Commercial / Invoices</div><h1>Invoice {{ $invoice->number }}</h1><p>Status: <strong>{{ $M::STATUSES[$invoice->status] }}</strong>@if($invoice->payment_reference) · reference {{ $invoice->payment_reference }}@endif</p></div>
    <a href="{{ route('admin.ads.invoices') }}">← All invoices</a>
</div>
<div class="filter no-print">
    @if($invoice->status === 'draft')<form method="post" action="{{ route('admin.ads.invoices.status', [$invoice, 'issue']) }}">@csrf<button class="primary">Issue invoice (dates it today)</button></form>@endif
    @if($invoice->status === 'issued')<form method="post" action="{{ route('admin.ads.invoices.status', [$invoice, 'paid']) }}" class="filter">@csrf<input name="payment_reference" maxlength="120" required placeholder="Bank / payment reference" aria-label="Payment reference"><button class="primary">Mark paid</button></form>@endif
    @if(in_array($invoice->status, ['draft', 'issued'], true))<form method="post" action="{{ route('admin.ads.invoices.status', [$invoice, 'void']) }}">@csrf<button>Cancel invoice</button></form>@endif
    <span class="muted">Use your browser's Print (or "Save as PDF") to send it.</span>
</div>

<article class="panel invoice-sheet">
    <header class="invoice-head">
        <div><strong class="serif">{{ $publisher }}</strong>@if($address = \App\Models\Setting::get('publisher.address'))<br><span class="preserve">{{ $address }}</span>@endif</div>
        <div class="invoice-meta"><h2>Invoice</h2><p>No. {{ $invoice->number }}<br>Date: {{ $invoice->issued_on?->format('j F Y') ?? 'draft' }}@if($invoice->due_on)<br>Due: {{ $invoice->due_on->format('j F Y') }}@endif</p></div>
    </header>
    <p><strong>Bill to:</strong> {{ $invoice->advertiser->name }}@if($invoice->advertiser->billing_address)<br><span class="preserve">{{ $invoice->advertiser->billing_address }}</span>@endif</p>
    <table>
        <thead><tr><th scope="col">Description</th><th scope="col">Period</th><th scope="col">Amount</th></tr></thead>
        <tbody>
            <tr><td>{{ $invoice->description }}@if($invoice->campaign)<br><span class="muted">Campaign: {{ $invoice->campaign->name }}</span>@endif</td>
                <td>@if($invoice->period_from){{ $invoice->period_from->format('j M Y') }} – {{ $invoice->period_to?->format('j M Y') }}@else — @endif</td>
                <td>{{ $M::money($invoice->amount_kobo) }}</td></tr>
            @if((float) $invoice->vat_percent > 0)<tr><td colspan="2">VAT {{ rtrim(rtrim($invoice->vat_percent, '0'), '.') }}%</td><td>{{ $M::money($invoice->vatKobo()) }}</td></tr>@endif
            <tr><th scope="row" colspan="2">Total ({{ $invoice->currency }})</th><td><strong>{{ $M::money($invoice->totalKobo()) }}</strong></td></tr>
        </tbody>
    </table>
    @if($invoice->status === 'paid')<p><strong>Paid</strong> on {{ $invoice->paid_on->format('j F Y') }}, reference {{ $invoice->payment_reference }}.</p>@endif
    @if($invoice->status === 'void')<p><strong>This invoice was cancelled.</strong></p>@endif
</article>
@endsection
