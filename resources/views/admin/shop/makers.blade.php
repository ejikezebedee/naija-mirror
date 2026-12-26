@extends('layouts.admin')
@section('title', 'Makers')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Makers</h1><p>Who makes your products, and who answers for them in the European Union. Buyers there must read the name, the postal address and an email address or web page beside the product. Everything here is public.</p></div></div>
@include('admin.shop.legal-links')
@error('maker')<div class="notice" role="alert">{{ $message }}</div>@enderror
@foreach([...$makers, new \App\Models\ShopMaker] as $maker)
@php($mine = old('which') !== null && (string) old('which') === (string) $maker->id)
<details class="panel" @if($mine && $errors->any() || $makers->isEmpty()) open @endif><summary>{{ $maker->exists ? $maker->name : 'A new company' }}</summary>
<form method="post" action="{{ $maker->exists ? route('admin.shop.makers.update', $maker) : route('admin.shop.makers.store') }}">@csrf @if($maker->exists) @method('PUT') @endif
    <input type="hidden" name="which" value="{{ $maker->id }}">
    <label>Name of the company or its trademark<input name="name" required maxlength="160" value="{{ $mine ? old('name') : $maker->name }}"></label>
    <label>Postal address, without the country<textarea name="address" rows="3" required maxlength="400">{{ $mine ? old('address') : $maker->address }}</textarea></label>
    <label>Country<select name="country" required><option value="">Choose</option>@foreach($countries as $code => $country)<option value="{{ $code }}" @selected(($mine ? old('country') : $maker->country) === $code)>{{ $country }}</option>@endforeach</select></label>
    <label>Email address or web page<input name="contact" required maxlength="200" value="{{ $mine ? old('contact') : $maker->contact }}"></label>
    <button class="primary">Save</button>
</form>
@if($maker->exists)<form method="post" action="{{ route('admin.shop.makers.destroy', $maker) }}">@csrf @method('DELETE')<button>Delete</button></form>@endif
</details>
@endforeach
@endsection
