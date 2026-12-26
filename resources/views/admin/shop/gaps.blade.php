@extends('layouts.admin')
@section('title', 'What is missing')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>What is missing</h1><p>Empty boxes of your products. Fill in only what you know is true. Buyers never see an empty one.</p></div></div>
@if($products->isEmpty())
<div class="panel"><p>{{ $any ? 'Nothing is missing.' : 'No products yet.' }}</p></div>
@else
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Product</th><th scope="col">Stops the sale</th><th scope="col">Pictures it waits for</th><th scope="col">Still empty</th></tr></thead>
        <tbody>@foreach($products as $row)<tr>
            <td><a href="{{ route('admin.shop.edit', $row['product']) }}">{{ $row['product']->name }}</a>{{ $row['product']->published ? '' : ' (hidden)' }}</td>
            <td>{{ implode(', ', $row['stops']) ?: 'Nothing' }}</td><td>{{ implode(', ', $row['waits']) ?: 'None' }}</td><td>{{ implode(', ', $row['more']) ?: 'Nothing' }}</td></tr>@endforeach</tbody>
    </table>
</div>
@endif
@endsection
