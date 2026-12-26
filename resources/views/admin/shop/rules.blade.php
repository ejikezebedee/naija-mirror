@extends('layouts.admin')
@section('title', 'Rules')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Rules</h1><p>“When this happens, do that.” A rule can email the office, show a notice to staff, or add a tag to a buyer. It never spends or returns money, never orders from a supplier, never changes a price and never writes to a buyer.</p></div><div><a class="pill" href="{{ route('admin.shop.work') }}">Regular work</a></div></div>
@unless(\App\Support\ShopSwitch::Rules->isOn())<div class="notice">Rules are switched off on the Shop page, so none of these does anything.</div>@endunless
<div class="panel table-scroll"><table><thead><tr><th scope="col">Rule</th><th scope="col">When</th><th scope="col">Does</th><th scope="col">So far</th><th scope="col">Now</th></tr></thead><tbody>
@forelse($rules as $r)<tr><td><a href="{{ route('admin.shop.rules.show', $r) }}">{{ $r->name }}</a></td><td>{{ $r->event->label() }}</td><td>{{ $r->does() }}</td>
<td>{{ $r->runs_count }}{{ $r->runs_count === 1 ? ' time' : ' times' }}@if($r->gave_up)<br><strong class="trend-down">{{ $r->gave_up }} gave up</strong>@endif</td><td>{{ $r->is_on ? 'On' : 'Off' }}</td></tr>
@empty<tr><td colspan="5">No rules yet. For example: “Every Monday: the figures of the week before”, email the office.</td></tr>@endforelse
</tbody></table></div>
<form class="panel" method="post" action="{{ route('admin.shop.rules.store') }}" data-once>@csrf <h2>New rule</h2>
@include('admin.shop.rule-fields')
<button class="primary">Save and try it out</button><p class="muted">It stays off until you turn it on.</p></form>
@endsection
