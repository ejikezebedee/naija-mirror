@extends('layouts.admin')
@section('title', 'Sheet '.$job->number())
@section('content')
<div class="print-page">
<div class="admin-heading"><div><div class="kicker no-print"><a href="{{ route('admin.shop.production.show', $job) }}">Back to {{ $job->number() }}</a></div><h1>{{ $job->number() }}: {{ $job->label() }}</h1>
    <p>{{ \App\Models\ProductionJob::KINDS[$job->kind] }}{{ $job->order ? ', order '.$job->order->number() : '' }}{{ $job->again_of ? ', instead of J-'.$job->again_of : '' }}. Made by: {{ $job->maker() }}.{{ $job->reason ? ' Made again because: '.$job->reason : '' }}</p></div></div>
@if($job->artwork === null && $job->obstacle())<div class="notice">{{ $job->obstacle() }}</div>@endif
<div class="panel">@include('admin.shop.production-facts', ['file' => fn (string $side, string $type) => route($files, [$job, $side, $type]), 'files' => true])</div>
<div class="panel"><h2>Checked</h2><p>Good: ________ &nbsp; Bad: ________ &nbsp; Name and day: ________________________</p></div>
</div>
@endsection
