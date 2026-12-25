@extends('layouts.admin')
@section('title', 'Job '.$job->number())
@section('content')
@php($step = fn (string $to) => route('admin.shop.production.step', [$job, $to]))
@php($open = in_array($job->status, ['waiting', 'making'], true))
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.production') }}">Production</a>@if($job->order && Gate::allows('shop.orders')) / <a href="{{ route('admin.shop.order.supply', $job->order) }}">Order {{ $job->order->number() }}</a>@endif</div><h1>{{ $job->number() }}: {{ $job->quantity }} × {{ $job->label() }}</h1>
    <p>{{ \App\Models\ProductionJob::KINDS[$job->kind] }}@if($job->again_of) instead of <a href="{{ route('admin.shop.production.show', $job->again_of) }}">J-{{ $job->again_of }}</a>@endif. {{ $job->statusLabel() }}. Made by: {{ $job->maker() }}.{{ $job->reason ? ' Made again because: '.$job->reason : '' }}</p></div></div>
@include('admin.shop.stock-links')
@if($job->isLate())<div class="notice">This is late: it had to be ready on {{ $job->due_on->format('j F Y') }}.</div>@endif
@if($job->artwork === null && $job->obstacle())<div class="notice">{{ $job->obstacle() }}</div>@endif
@if($open && $job->supplierObstacle())<div class="notice">{{ $job->supplierObstacle() }}@if(Gate::any(['shop.purchases', 'shop.supply_approve'])) <a href="{{ route('admin.shop.supplier-orders.show', $job->supplier_order_id) }}">Open it</a>@endif</div>@endif
<div class="panel"><h2>What to make</h2>@include('admin.shop.production-facts', ['file' => fn (string $side, string $type) => route('admin.shop.production.file', [$job, $side, $type]), 'files' => true])
    <p><a href="{{ route('admin.shop.production.sheet', $job) }}">Open the sheet to print</a></p></div>
@if($open || $job->status === 'made' || $job->canBeCancelled())
<div class="panel supply-steps"><h2>Where it stands</h2>
    @if($job->status === 'waiting' && ! $job->supplierObstacle())<form method="post" action="{{ $step('making') }}">@csrf<button class="primary">It is being made</button></form>@endif
    @if($job->status === 'making')<form method="post" action="{{ $step('waiting') }}">@csrf<button>Not started after all</button></form>@endif
    @if($open && ! $job->supplierObstacle())<form method="post" action="{{ $step('made') }}">@csrf<button class="primary">It is made</button></form>@endif
    @if(in_array($job->status, ['making', 'made'], true))<form method="post" action="{{ $step('failed') }}">@csrf<label>What went wrong<input name="why" maxlength="300" required value="{{ old('why') }}"></label><button>All of it went wrong</button></form>@endif
    @if($job->canBeCancelled())<details><summary>{{ $job->status === 'failed' ? 'Give this job up, so a supplier can make the pieces' : 'Cancel this job' }}</summary><form method="post" action="{{ $step('cancelled') }}">@csrf<button>Cancel it</button></form></details>@endif
</div>
@endif
@if($job->status === 'made')
<form class="panel" method="post" action="{{ route('admin.shop.production.check', $job) }}" enctype="multipart/form-data" data-once>@csrf<h2>Check it</h2><p>Look at every piece: the right size and colour, the print in the right place, no faults. Good and bad together must be {{ $job->quantity }}.</p>
    <div class="field-pair"><label>Good<input type="number" name="good" min="0" max="{{ $job->quantity }}" required inputmode="numeric" value="{{ old('good') }}"></label><label>Bad<input type="number" name="bad" min="0" max="{{ $job->quantity }}" required inputmode="numeric" value="{{ old('bad') }}"></label></div>
    <label>What is wrong with the bad ones<textarea name="note" rows="2" maxlength="500">{{ old('note') }}</textarea></label>
    <label>Photos (optional, {{ \App\Services\Shop\Suppliers\SupplierFiles::MOST_PHOTOS }} at most)<input type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp"></label>
    <button class="primary">Save the check</button></form>
@endif
@foreach($job->checks as $check)
<div class="panel"><h2>Checked {{ $check->created_at->format('j F Y, H:i') }}</h2><p>{{ $check->good }} good, {{ $check->bad }} bad. {{ $check->user?->name }}</p>@if($check->note)<p class="preserve">{{ $check->note }}</p>@endif
    @if($check->photos->isNotEmpty())<div class="order-designs">@foreach($check->photos as $photo)<figure><a href="{{ route('admin.shop.production.photo', [$job, $photo->id]) }}"><img src="{{ route('admin.shop.production.photo', [$job, $photo->id]) }}" alt="Photo {{ $loop->iteration }} of this check" loading="lazy"></a></figure>@endforeach</div>@endif</div>
@endforeach
@if($job->toRepeat())
<form class="panel" method="post" action="{{ route('admin.shop.production.again', $job) }}" data-once>@csrf<h2>Make the bad ones again</h2>@if($job->supplier_order_id)<p>This becomes a new supplier order that somebody must approve and send.</p>@endif
    <div class="field-pair"><label>How many<input type="number" name="quantity" min="1" max="{{ $job->toRepeat() }}" required inputmode="numeric" value="{{ old('quantity', $job->toRepeat()) }}"></label><label>Why<input name="reason" maxlength="300" required value="{{ old('reason') }}"></label></div><button class="primary">Make a new job</button></form>
@endif
@if($job->again->isNotEmpty())<p>Made again as: @foreach($job->again as $a)<a href="{{ route('admin.shop.production.show', $a) }}">{{ $a->number() }}</a> ({{ $a->statusLabel() }}){{ $loop->last ? '' : ', ' }}@endforeach</p>@endif
@if($open)
<form class="panel" method="post" action="{{ route('admin.shop.production.update', $job) }}">@csrf @method('PUT')<h2>Change it</h2>
    <label>Ready by (optional)<input type="date" name="due_on" value="{{ old('due_on', $job->due_on?->toDateString()) }}"></label>
    @if($job->isFixed())<p>The supplier order is approved, so only the day can change here.</p>@else
    @if($job->artwork_id === null)<label>Where it is printed (optional)<input name="positions" maxlength="300" value="{{ old('positions', $job->positions) }}"></label>@endif
@include('admin.shop.production-fields', ['of' => $job])
    @endif
    <button>Save</button></form>
@endif
@can('shop.purchases')
<form class="panel" method="post" action="{{ route('admin.shop.production.cost', $job) }}">@csrf @method('PUT')<h2>What it cost you</h2><p>For all pieces of this job together. Leave out what stands on a supplier order already.</p>
    <div class="field-pair"><label>Cost (optional)<input name="cost" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ old('cost', $job->cost_minor === null ? '' : \App\Support\Csv::money($job->cost_minor)) }}"></label><label>Currency<select name="currency">@foreach(\App\Support\Money::CURRENCIES as $code => $sign)<option @selected(old('currency', $job->currency ?? $job->order?->currency) === $code)>{{ $code }}</option>@endforeach</select></label></div><button>Save</button></form>
@endcan
@include('admin.shop.supply-history', ['events' => $job->events])
@endsection
