@extends('layouts.admin')
@section('title', 'Production')
@section('content')
@php($statuses = \App\Models\ProductionJob::STATUSES)
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Production</h1><p>What has to be printed or sewn, from waiting to checked. New jobs come from an order’s page.</p></div></div>
@include('admin.shop.stock-links')
<nav class="filter" aria-label="Which jobs">@foreach(['open' => 'To do', 'late' => 'Late ('.$late.')', 'repeat' => 'With bad pieces', 'all' => 'All'] as $key => $name)@if($key !== 'late' || $late)<a href="{{ route('admin.shop.production', ['show' => $key]) }}" @if($show === $key) aria-current="page" class="pill" @endif>{{ $name }}</a> @endif @endforeach
@foreach($statuses as $key => $name)@if($counts[$key] ?? 0)<a href="{{ route('admin.shop.production', ['show' => $key]) }}" @if($show === $key) aria-current="page" class="pill" @endif>{{ $name }} ({{ $counts[$key] }})</a> @endif @endforeach</nav>
<div class="panel table-scroll"><table><thead><tr><th scope="col">Job</th><th scope="col">What</th><th scope="col">Made by</th><th scope="col">Ready by</th><th scope="col">State</th></tr></thead><tbody>
    @forelse($jobs as $j)<tr><td><a href="{{ route('admin.shop.production.show', $j) }}">{{ $j->number() }}</a><br><span class="muted">{{ $j->order ? 'Order '.$j->order->number() : \App\Models\ProductionJob::KINDS[$j->kind] }}</span></td><td>{{ $j->quantity }} × {{ $j->label() }}</td><td>{{ $j->maker() }}</td><td>{{ $j->due_on?->format('j M Y') }}@if($j->isLate())<br><strong>Late</strong>@endif</td><td>{{ $j->statusLabel() }}@if($j->toRepeat())<br><strong>{{ $j->toRepeat() }} to make again</strong>@endif</td></tr>
    @empty<tr><td colspan="5">Nothing here.</td></tr>@endforelse
</tbody></table>{{ $jobs->links() }}</div>
<div class="panel"><h2>This month</h2><p>{{ $month['good'] + $month['bad'] === 0 ? 'Nothing was checked yet.' : $month['good'].' good, '.$month['bad'].' bad ('.round($month['bad'] * 100 / ($month['good'] + $month['bad']), 1).'% bad).' }}@if($costs->isNotEmpty()) Costs written down on jobs: {{ $costs->map(fn ($cost, $code) => \App\Support\Money::label((int) $cost, $code))->join(' + ') }}.@endif</p>
    <p><a href="{{ route('admin.shop.production.csv') }}" download>Download all jobs (CSV)</a></p></div>
<form class="panel" method="post" action="{{ route('admin.shop.production.sample') }}" data-once>@csrf <input type="hidden" name="form" value="{{ old('form', (string) \Illuminate\Support\Str::uuid()) }}"><h2>Make a sample</h2><p>To see a product yourself before you sell it. It changes no stock.</p>
    <div class="field-pair"><label>Product<select name="item" required><option value="">Choose</option>@foreach($products as $p)@foreach(array_keys($p->options ?: ['' => 0]) as $size)@php($key = $p->id.'|'.$size)<option value="{{ $key }}" @selected(old('item') === $key)>{{ $p->name }}{{ $size === '' ? '' : ', '.$size }}</option>@endforeach @endforeach</select></label>
        <label>How many<input type="number" name="quantity" min="1" max="1000" required inputmode="numeric" value="{{ old('quantity', 1) }}"></label>
        <label>Who makes it<select name="supplier"><option value="">My own workshop</option>@foreach($suppliers as $s)<option value="{{ $s->id }}" @selected((string) old('supplier') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></label>
        <label>Ready by (optional)<input type="date" name="due_on" value="{{ old('due_on') }}"></label></div>
    <label>Where it is printed (optional)<input name="positions" maxlength="300" value="{{ old('positions') }}"></label><button>Write it down</button></form>
@if($products->isNotEmpty())<details class="panel"><summary>How each product is made</summary><ul class="plain-list">@foreach($products as $p)<li><a href="{{ route('admin.shop.making', $p) }}">{{ $p->name }}</a></li>@endforeach</ul></details>@endif
@endsection
