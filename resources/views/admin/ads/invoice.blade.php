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

@include('admin.ads.partials.invoice-sheet', ['invoice' => $invoice])
@endsection
