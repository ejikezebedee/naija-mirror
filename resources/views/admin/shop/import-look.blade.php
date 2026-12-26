@extends('layouts.admin')
@section('title', 'Look at the table first')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Look first</h1><p>Nothing has changed yet. This is what your table would do.</p></div></div>
@if($again)<div class="notice" role="alert">Something in the shop changed since you looked. Nothing was done. Please look again.</div>@endif
@if($lines === [])
<div class="panel"><p>The table changes nothing. Everything in it is already so.</p><a class="button" href="{{ route('admin.shop') }}">Back to the shop</a></div>
@else
<p>{{ $added }} new, {{ $changed }} changed, {{ $same }} stay as they are.@if($added) New products start hidden, with nothing in stock.@endif</p>
<div class="panel table-scroll">
    <table>
        <thead><tr><th scope="col">Line</th><th scope="col">Product</th><th scope="col">What changes</th></tr></thead>
        <tbody>@foreach($lines as $line)<tr><td>{{ $line['line'] }}</td><td>{{ $line['name'] }}@if($line['code'] !== '')<br><small>{{ $line['code'] }}</small>@endif @if($line['new'])<span class="pill">New</span>@endif</td>
            <td><ul class="plain-list">@foreach($line['changes'] as $change)<li>{{ $change }}</li>@endforeach</ul></td></tr>@endforeach</tbody>
    </table>
</div>
<form class="panel" method="post" action="{{ route('admin.shop.products.import') }}" data-once>@csrf
    <input type="hidden" name="text" value="{{ $text }}"><input type="hidden" name="seen" value="{{ $seen }}">
    <button class="primary">Change them now</button> <a href="{{ route('admin.shop') }}">Do nothing</a>
</form>
@endif
@endsection
