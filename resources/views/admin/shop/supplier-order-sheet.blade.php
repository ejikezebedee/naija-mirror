@extends('layouts.admin')
@section('title', 'Order '.$o->number())
@section('content')
@php($to = \App\Services\Shop\Suppliers\SupplierOrderSheet::sendTo($o, $buyer))
@php($jobs = $o->jobs->where('status', '!=', 'cancelled')->where('supplier_id', $o->supplier_id))
<div class="print-page">
<div class="admin-heading"><div><div class="kicker no-print">@if($office)<a href="{{ route('admin.shop.supplier-orders.show', $o) }}">Back to {{ $o->number() }}</a>@else<a href="{{ route('admin.supply') }}">Orders for you</a>@endif</div><h1>Order {{ $o->number() }}</h1>
    <p>{{ config('app.name') }} for {{ $o->supplier->name }}{{ $o->sent_at ? ', '.$o->sent_at->format('j F Y') : '' }}.@if(! $office) {{ ['sent' => 'New: please say yes or no.', 'confirmed' => 'You said yes.', 'dispatched' => 'You sent it.', 'arrived' => 'It arrived.'][$o->status] }}@endif</p></div></div>
@if($office && $o->isDraft())<div class="notice">Not approved yet. Do not send it.</div>@endif
@if($o->order->isOff() && $o->status !== 'arrived')<div class="notice">Stop: this order is no longer wanted.{{ $office ? '' : ' Please ask the shop.' }}</div>@endif
<div class="panel table-scroll"><h2>What we need</h2>
    <table><thead><tr><th scope="col">Product</th><th scope="col">Size</th><th scope="col">Your code</th><th scope="col">Our code</th><th scope="col">Pieces</th></tr></thead><tbody>
    @foreach($o->lines as $l)<tr><td>{{ $l->name }}</td><td>{{ $l->option }}</td><td>{{ $l->their_code }}</td><td>{{ $l->sku }}</td><td>{{ $l->quantity }}</td></tr>@endforeach
    </tbody></table>
    @if($o->note)<p class="preserve">{{ $o->note }}</p>@endif
</div>
<div class="panel"><h2>Send it to</h2>
    @if($to !== null)<p class="preserve">{{ $to }}</p>@elseif($o->ship_to === 'buyer')<p>{{ $office && $buyer === false ? 'A buyer. Your role does not show who it is.' : 'A buyer. The address is not shown any more.' }}</p>@else<p>{{ config('app.name') }}. {{ $office ? 'Write your address on the Supplier orders page.' : 'Please ask the shop for the address.' }}</p>@endif</div>
@foreach($jobs as $job)
<div class="panel"><h2>To make: {{ $job->quantity }} × {{ $job->label() }} ({{ $job->number() }})</h2>
    @include('admin.shop.production-facts', ['file' => fn (string $side, string $type) => $office ? route('admin.shop.production.file', [$job, $side, $type]) : route('admin.supply.file', [$o->id, $job->id, $side, $type]), 'files' => ! $office || Gate::allows('shop.production')])
    @if(! $office && in_array($job->status, ['waiting', 'making'], true) && $o->status !== 'arrived')<div class="no-print supply-steps">@if($job->status === 'waiting')<form method="post" action="{{ route('admin.supply.job', [$o->id, $job->id, 'making']) }}">@csrf<button>We are making it</button></form>@endif<form method="post" action="{{ route('admin.supply.job', [$o->id, $job->id, 'made']) }}">@csrf<button>It is made</button></form></div>@endif
    @if(! $office)<p>{{ $job->statusLabel() }}{{ $job->reason ? '. Made again because: '.$job->reason : '' }}</p>@endif
</div>
@endforeach
<p class="no-print"><a href="{{ $office ? route('admin.shop.supplier-orders.csv', $o) : route('admin.supply.csv', $o->id) }}" download>Download as a table (CSV)</a></p>
@if(! $office && $o->isRunning())
<div class="no-print">
@if($o->status !== 'dispatched' && ! $o->order->isOff())
<form class="panel" method="post" action="{{ route('admin.supply.step', [$o->id, 'confirm']) }}">@csrf<h2>{{ $o->status === 'confirmed' ? 'Change the day' : 'Can you do it?' }}</h2><div class="field-pair"><label>It will arrive on (optional)<input type="date" name="expected_on" value="{{ old('expected_on', $o->expected_on?->toDateString()) }}"></label><label>Your own order number (optional)<input name="their_number" maxlength="80" value="{{ old('their_number', $o->their_number) }}"></label></div><button class="primary">{{ $o->status === 'confirmed' ? 'Save' : 'Yes, we do it' }}</button></form>
@endif
<form class="panel" method="post" action="{{ route('admin.supply.step', [$o->id, 'dispatch']) }}">@csrf<h2>Did you send it?</h2><label>Tracking number or link (optional)<input name="tracking" maxlength="200" value="{{ old('tracking', $o->tracking) }}"></label><button>{{ $o->status === 'dispatched' ? 'Save the tracking' : 'It is on its way' }}</button></form>
@if($o->status !== 'dispatched')
<details class="panel"><summary>We cannot do it</summary><form method="post" action="{{ route('admin.supply.step', [$o->id, 'refused']) }}">@csrf<label>Why<input name="why" required maxlength="300" value="{{ old('why') }}"></label><button>Say no</button></form></details>
@endif
</div>
@endif
</div>
@endsection
