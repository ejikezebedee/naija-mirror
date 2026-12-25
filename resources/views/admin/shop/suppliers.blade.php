@extends('layouts.admin')
@section('title', 'Suppliers')
@section('content')
<div class="admin-heading"><div><div class="kicker">@can('shop.manage')<a href="{{ route('admin.shop') }}">Shop</a>@else Shop @endcan</div><h1>Suppliers</h1><p>Who you buy from. The site never writes to them.</p></div></div>
@include('admin.shop.stock-links')
<div class="panel table-scroll"><table><thead><tr><th scope="col">Name</th><th scope="col">Person</th><th scope="col">Days they need</th></tr></thead><tbody>
    @forelse($suppliers as $s)<tr><td><a href="{{ route('admin.shop.suppliers.edit', $s) }}">{{ $s->name }}</a>{{ $s->archived_at ? ' (not used now)' : ($s->paused_at ? ' (paused)' : '') }}</td><td>{{ $s->contact }}</td><td>{{ $s->lead_days }}</td></tr>@empty<tr><td colspan="3">No suppliers yet.</td></tr>@endforelse
</tbody></table></div>
<form class="panel" method="post" action="{{ route('admin.shop.suppliers.store') }}" data-once>@csrf<h2>Add a supplier</h2>
@include('admin.shop.supplier-fields')
    <button class="primary">Add</button></form>
@endsection
