@extends('layouts.advertiser')
@section('title', 'Invoices')
@section('content')
@php($M = \App\Models\AdInvoice::class)
<div class="admin-heading"><div><div class="kicker">Advertiser portal</div><h1>Invoices</h1>
    <p>Invoices we have issued to {{ $advertiser->name }}. Pay by bank transfer as shown on the invoice; online payment is not available yet. We mark an invoice paid when the money arrives.</p></div></div>
<section class="panel" aria-labelledby="inv-list">
    <h2 id="inv-list" class="sr">Invoice list</h2>
    @if($invoices->isEmpty())
        <p>No invoices yet.</p>
    @else
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Number</th><th scope="col">Date</th><th scope="col">Description</th><th scope="col">Total</th><th scope="col">Status</th></tr></thead>
        <tbody>@foreach($invoices as $invoice)<tr>
            <td><a href="{{ route('advertiser.invoices.show', $invoice->id) }}">{{ $invoice->number }}</a></td>
            <td>{{ $invoice->issued_on?->format('j M Y') }}</td>
            <td>{{ $invoice->description }}</td>
            <td>{{ $M::money($invoice->totalKobo()) }}</td>
            <td><span class="pill">{{ $M::STATUSES[$invoice->status] }}</span></td></tr>@endforeach</tbody>
    </table></div>
    {{ $invoices->links() }}
    @endif
</section>
@endsection
