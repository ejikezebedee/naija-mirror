@extends('layouts.admin')
@section('title', 'Discounts')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Discounts</h1><p>One discount counts for an order: the one that saves the buyer most.</p></div></div>
@include('admin.shop.checkout-links')
@unless(\App\Support\ShopSwitch::Discounts->isOn())<div class="notice">Discounts are switched off on the Shop page, so none of these counts.</div>@endunless
<div class="panel table-scroll"><table><thead><tr><th scope="col">Discount</th><th scope="col">Takes off</th><th scope="col">When</th><th scope="col">Used</th><th scope="col">Now</th></tr></thead><tbody>
@forelse($discounts as $d)<tr><td><a href="{{ route('admin.shop.discounts.edit', $d) }}">{{ $d->name }}</a><br><span class="muted">{{ $d->code ?? 'Counts by itself' }}</span></td>
<td>{{ $d->kind === 'percent' ? $d->percent.'%' : ($d->kind === 'delivery' ? 'Usual delivery' : collect($d->amounts)->map(fn ($minor, $code) => \App\Support\Money::label($minor, $code))->join(', ')) }}</td>
<td>{{ $d->starts_at ? 'From '.$d->starts_at->format('j M Y, H:i') : '' }} {{ $d->ends_at ? 'until '.$d->ends_at->format('j M Y, H:i') : '' }}{{ $d->starts_at || $d->ends_at ? ' UTC' : 'Always' }}</td>
<td>{{ (int) ($used[$d->id] ?? 0) }}{{ $d->most ? ' of '.$d->most : '' }}</td>
<td>{{ ! $d->active ? 'Off' : ($d->runs() ? 'On' : ($d->ends_at?->isPast() ? 'Ended' : 'Not started')) }}</td></tr>
@empty<tr><td colspan="5">No discounts. Everybody pays your prices.</td></tr>@endforelse
</tbody></table></div>
<form class="panel" method="post" action="{{ route('admin.shop.discounts.store') }}">@csrf <h2>New discount</h2>
@include('admin.shop.discount-fields')
<button class="primary">Make this discount</button></form>
@endsection
