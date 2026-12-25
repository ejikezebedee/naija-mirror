@extends('layouts.admin')
@section('title', 'How '.$product->name.' is made')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.production') }}">Production</a></div><h1>How “{{ $product->name }}” is made</h1><p>Every new job of this product starts with this. You can change it on the job. Buyers do not see it.</p></div></div>
@include('admin.shop.stock-links')
<form class="panel" method="post" action="{{ route('admin.shop.making.save', $product) }}">@csrf @method('PUT')
@include('admin.shop.production-fields', ['of' => $making])
    <button class="primary">Save</button></form>
@endsection
