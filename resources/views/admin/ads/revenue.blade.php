@extends('layouts.admin')
@section('title', 'Advertising revenue')
@section('content')
@php($money = fn ($kobo) => \App\Models\AdInvoice::money((int) $kobo))
<div class="admin-heading">
    <div><div class="kicker">Commercial / Advertising</div><h1>Advertising revenue</h1>
        <p><strong>Delivered</strong> is the value of adverts shown at each campaign's agreed price (never above its budget). <strong>Invoiced</strong> is what was billed (with VAT) and <strong>paid</strong> what has been received. Only “paid” is money in the bank. Months are UTC.</p></div>
    <div>@can('ads.invoices')<a href="{{ route('admin.ads.invoices') }}">Invoices →</a>@endcan</div>
</div>

<section class="panel" aria-labelledby="rev-summary">
    <h2 id="rev-summary">Last 12 months</h2>
    <div class="metrics">
        <div class="metric"><span class="kicker">Delivered</span><strong>{{ $money($report['totals']['delivered']) }}</strong></div>
        <div class="metric"><span class="kicker">Invoiced</span><strong>{{ $money($report['totals']['invoiced']) }}</strong></div>
        <div class="metric"><span class="kicker">Paid</span><strong>{{ $money($report['totals']['paid']) }}</strong></div>
        <div class="metric"><span class="kicker">Outstanding now</span><strong>{{ $money($report['outstanding']) }}</strong><small>{{ $report['overdue'] > 0 ? $money($report['overdue']).' overdue' : 'nothing overdue' }}</small></div>
    </div>
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Month</th><th scope="col">Delivered</th><th scope="col">Invoiced</th><th scope="col">Paid</th></tr></thead>
        <tbody>@foreach(array_reverse($report['months'], true) as $month => $row)<tr><td>{{ \Illuminate\Support\Carbon::createFromFormat('!Y-m', $month, 'UTC')->format('F Y') }}</td><td>{{ $money($row['delivered']) }}</td><td>{{ $money($row['invoiced']) }}</td><td>{{ $money($row['paid']) }}</td></tr>@endforeach</tbody>
    </table></div>
</section>

<section class="panel" aria-labelledby="rev-advertisers">
    <h2 id="rev-advertisers">By advertiser (all time)</h2>
    @if($report['advertisers'] === [])
        <p>No delivery or invoices yet.</p>
    @else
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Advertiser</th><th scope="col">Delivered</th><th scope="col">Invoiced</th><th scope="col">Paid</th><th scope="col">Outstanding</th></tr></thead>
        <tbody>@foreach($report['advertisers'] as $row)<tr><td>{{ $row['name'] }}</td><td>{{ $money($row['delivered']) }}</td><td>{{ $money($row['invoiced']) }}</td><td>{{ $money($row['paid']) }}</td><td>{{ $money($row['outstanding']) }}</td></tr>@endforeach</tbody>
    </table></div>
    @endif
</section>

<section class="panel" aria-labelledby="rev-providers">
    <h2 id="rev-providers">Online payments and ad networks</h2>
    <p>Prepared for later, all <strong>switched off</strong>. No account has been opened and no key is stored. Switching one on is the owner's decision; an ad network also needs a certified consent tool so readers can say yes or no to advertising cookies first.</p>
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Service</th><th scope="col">Kind</th><th scope="col">State</th></tr></thead>
        <tbody>
            @foreach($payments as $p)<tr><td>{{ $p->label() }}</td><td>Invoice payments</td><td>{{ $p->isActive() ? 'On' : 'Off' }}</td></tr>@endforeach
            @foreach($networks as $n)<tr><td>{{ $n->label() }}</td><td>Ad network (needs reader consent)</td><td>{{ $n->isActive() ? 'On' : 'Off' }}</td></tr>@endforeach
        </tbody>
    </table></div>
    <p class="muted">Today invoices are paid by bank transfer and marked paid with the bank reference{{ $activePayment ? '' : '; no online payment provider is active' }}.</p>
</section>
@endsection
