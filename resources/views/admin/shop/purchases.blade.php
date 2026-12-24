@extends('layouts.admin')
@section('title', 'Purchases')
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Purchases</h1><p>What you buy to sell. You order and pay the supplier yourself; here you keep track of it.</p></div></div>
@include('admin.shop.stock-links')
<div class="panel table-scroll"><table><thead><tr><th scope="col">Purchase</th><th scope="col">Supplier</th><th scope="col">What</th><th scope="col">Expected</th><th scope="col">Where it stands</th></tr></thead><tbody>
    @forelse($purchases as $p)@php($late = $p->isOpen() && $p->expected_on?->isBefore(today()))<tr><td><a href="{{ route('admin.shop.purchases.show', $p) }}">{{ $p->number() }}</a></td><td>{{ $p->supplier->name }}</td><td>{{ (int) $p->lines->sum('quantity') }} pieces</td><td>{{ $p->expected_on?->format('j M Y') }}@if($late) <strong class="trend-down">Late</strong>@endif</td><td>{{ \App\Models\Purchase::STATUSES[$p->status] }}</td></tr>@empty<tr><td colspan="5">No purchases yet.</td></tr>@endforelse
</tbody></table>{{ $purchases->links() }}</div>
@can('shop.purchases')
@if($suppliers->isEmpty())<div class="panel"><p>Add a <a href="{{ route('admin.shop.suppliers') }}">supplier</a> first.</p></div>
@else<form class="panel" method="post" action="{{ route('admin.shop.purchases.store') }}" data-once>@csrf<h2>New purchase</h2>
@include('admin.shop.purchase-fields', ['purchase' => null])
    <button class="primary">Start</button></form>@endif
@endcan
@endsection
