@extends('layouts.admin')
@section('title', 'Buyers')
@section('content')
<div class="admin-heading"><div><div class="kicker">Shop</div><h1>Buyers</h1><p>Everybody who paid for an order. Practice payments do not count.</p></div></div>
@include('admin.shop.care-links')
<form method="post" action="{{ route('admin.shop.customers.find') }}" class="inline-form" role="search" aria-label="Buyers">@csrf<label>Find a buyer by the whole email address<input name="email" type="email" maxlength="255" required autocomplete="off"></label><button>Find</button></form>
<nav class="filter" aria-label="Which buyers">@foreach(\App\Services\Shop\Care\CustomerFile::GROUPS as $key => $name)<a href="{{ route('admin.shop.customers', $key === 'all' ? [] : ['group' => $key]) }}" @if($group === $key && $tag === null) aria-current="true" class="pill" @endif>{{ $name }}</a> @endforeach
@foreach($tags as $one)<a href="{{ route('admin.shop.customers', ['tag' => $one]) }}" @if($tag === $one) aria-current="true" class="pill" @endif>Tag: {{ $one }}</a> @endforeach</nav>
<p class="muted">One order: exactly one, in the last {{ \App\Services\Shop\Care\CustomerFile::LAPSED }} months. Comes back: two or more, the last one in that time. Long gone: nothing in that time. Got money back: at least one refund, and they are in one of the other groups too.</p>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Buyer</th><th scope="col">Orders</th><th scope="col">Last order</th></tr></thead>
        <tbody>@forelse($customers as $c)<tr><td><a href="{{ route('admin.shop.customers.show', $c->email_hash) }}">{{ $c->email }}</a></td><td>{{ $c->getAttribute('orders') }}</td><td>{{ \Illuminate\Support\Carbon::parse($c->getAttribute('last'))->format('j F Y') }}</td></tr>
        @empty<tr><td colspan="3">Nobody here.</td></tr>@endforelse</tbody>
    </table>
    {{ $customers->links() }}
</div>
@endsection
