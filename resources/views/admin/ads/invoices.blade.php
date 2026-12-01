@extends('layouts.admin')
@section('title', 'Advertising invoices')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Commercial / Invoices</div><h1>Invoices</h1>
        <p>Invoice records for advertisers. The site does not take payments: issue the invoice, then mark it paid with the bank or payment reference when the money arrives.</p></div>
    <a href="{{ route('admin.ads') }}">← Advertising</a>
</div>
<details class="panel" @if($invoices->isEmpty()) open @endif><summary><strong>New invoice</strong></summary>
    <form method="post" action="{{ route('admin.ads.invoices.store') }}">
        @csrf
        <div class="editor-grid">
            <div>
                <label>Advertiser<select name="advertiser_id" required><option value="">Choose</option>@foreach($advertisers as $a)<option value="{{ $a->id }}" @selected((int) old('advertiser_id') === $a->id)>{{ $a->name }}</option>@endforeach</select></label>
                <label>Campaign (optional)<select name="campaign_id"><option value="">None</option>@foreach($campaigns as $c)<option value="{{ $c->id }}" @selected((int) old('campaign_id') === $c->id)>{{ $c->name }} ({{ $c->advertiser->name }})</option>@endforeach</select></label>
                <label>Description<input name="description" maxlength="300" required value="{{ old('description') }}" placeholder="e.g. Homepage leaderboard, 1–31 December 2026"></label>
            </div>
            <div>
                <label>Amount before VAT (naira)<input type="number" name="amount_naira" min="0" step="0.01" required value="{{ old('amount_naira') }}"></label>
                <label>VAT % (ask your accountant; 0 if not registered)<input type="number" name="vat_percent" min="0" max="100" step="0.01" value="{{ old('vat_percent', 0) }}"></label>
                <label>Period from<input type="date" name="period_from" value="{{ old('period_from') }}"></label>
                <label>Period to<input type="date" name="period_to" value="{{ old('period_to') }}"></label>
                <label>Due on<input type="date" name="due_on" value="{{ old('due_on') }}"></label>
            </div>
        </div>
        <button class="primary">Create draft invoice</button>
    </form>
</details>
@if($invoices->isNotEmpty())
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Number</th><th scope="col">Advertiser</th><th scope="col">Description</th><th scope="col">Total</th><th scope="col">Status</th></tr></thead>
    <tbody>@foreach($invoices as $i)<tr><td><a href="{{ route('admin.ads.invoice', $i) }}">{{ $i->number }}</a></td><td>{{ $i->advertiser->name }}</td><td>{{ $i->description }}</td><td>{{ \App\Models\AdInvoice::money($i->totalKobo()) }}</td><td>{{ \App\Models\AdInvoice::STATUSES[$i->status] }}@if($i->paid_on) · {{ $i->paid_on->format('j M Y') }}@endif</td></tr>@endforeach</tbody>
</table></div>
{{ $invoices->links() }}
@endif
@endsection
