@extends('layouts.advertiser')
@section('title', 'Invoice '.$invoice->number)
@section('content')
<div class="admin-heading no-print">
    <div><div class="kicker">Advertiser portal / Invoices</div><h1>Invoice {{ $invoice->number }}</h1><p>Status: <strong>{{ \App\Models\AdInvoice::STATUSES[$invoice->status] }}</strong></p></div>
    <a href="{{ route('advertiser.invoices') }}">← All invoices</a>
</div>
<p class="muted no-print">Use your browser's Print (or "Save as PDF") for a copy.</p>
@include('admin.ads.partials.invoice-sheet', ['invoice' => $invoice])
@endsection
