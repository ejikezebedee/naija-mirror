@extends('layouts.admin')
@section('title', $discount->name)
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a> / <a href="{{ route('admin.shop.discounts') }}">Discounts</a></div><h1>{{ $discount->name }}</h1><p>A change does not touch orders that are paid already.</p></div></div>
@include('admin.shop.checkout-links')
<form class="panel" method="post" action="{{ route('admin.shop.discounts.update', $discount) }}">@csrf @method('PUT')
@include('admin.shop.discount-fields')
<button class="primary">Save</button></form>
@endsection
