{{-- The printable invoice (staff screen and advertiser portal). Records only: the site takes no payments. --}}
@php($M = \App\Models\AdInvoice::class)
@php($publisher = \App\Models\Setting::get('publisher.legal_name') ?: config('app.name'))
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
