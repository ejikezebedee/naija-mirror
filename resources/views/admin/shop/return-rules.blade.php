@extends('layouts.admin')
@section('title', 'Rules for returns')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.returns') }}">Returns</a></div><h1>Rules for returns</h1><p>Buyers read only what you write here. What is empty is promised to nobody.</p></div></div>
@include('admin.shop.care-links')
@php($missing = array_filter(['for how many days people can send things back' => $rules['days'] === null, 'who pays when somebody changed their mind' => $rules['pays'] === null, 'who pays when something is wrong' => $rules['pays_fault'] === null, 'the address for returns' => $rules['address'] === null, 'what counts for a buyer’s own design' => $rules['own'] === null, 'what counts for files' => $rules['files'] === null]))
@if($missing)<div class="notice">Still empty: {{ collect(array_keys($missing))->join(', ', ' and ') }}.{{ $rules['address'] === null ? ' Without the address you cannot ask a buyer to send something back.' : '' }}</div>@endif
<form class="panel" method="post" action="{{ route('admin.shop.returns.rules') }}">@csrf @method('PUT')
    <p>The law of a buyer’s country can give them more than this, and nothing you write takes that away. Ask your lawyer which days and words are right for the countries you sell to.</p>
    <label>Days to send something back after it arrived (empty = not said)<input name="days" type="number" min="1" max="3650" value="{{ old('days', $rules['days']) }}"></label>
    <p class="muted">Only for people who changed their mind or need another size. If something is wrong with a product, the days never count, and buyers read that.</p>
    @foreach(['pays' => 'Who pays for sending it back when somebody changed their mind?', 'pays_fault' => 'Who pays when something is wrong with it?'] as $key => $label)
    <label>{{ $label }}<select name="{{ $key }}"><option value="">Not said</option>@foreach(\App\Services\Shop\Returns\ReturnRules::PAYS as $value => $name)<option value="{{ $value }}" @selected(old($key, $rules[$key]) === $value)>{{ $name }}</option>@endforeach</select></label>
    @endforeach
    <label>Address for returns<textarea name="address" rows="5" maxlength="500">{{ old('address', $rules['address']) }}</textarea></label>
    <label>Your words for products made to a buyer’s own design (empty = nothing special is said)<textarea name="own" rows="3" maxlength="500">{{ old('own', $rules['own']) }}</textarea></label>
    <p class="muted">Only for things a buyer designed in the studio. A size or colour from your list is an ordinary product.</p>
    <label>Your words for files people download (empty = nothing special is said)<textarea name="files" rows="3" maxlength="500">{{ old('files', $rules['files']) }}</textarea></label>
    <button class="primary">Save</button>
</form>
@endsection
