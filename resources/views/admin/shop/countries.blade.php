@extends('layouts.admin')
@section('title', 'Countries')
@section('content')
<div class="admin-heading"><div><div class="kicker">Shop</div><h1>Countries</h1><p>Where people can order things that are posted, and what is still missing here for each country. The site cannot know whether you may sell somewhere. Ask a lawyer and a tax adviser before you open a country.</p></div></div>
@include('admin.shop.legal-links')
@foreach($markets as $key => $m)
@php($facts = \App\Services\Shop\Legal\CountryCheck::facts($key))
<section class="panel" id="market-{{ $key }}" aria-labelledby="market-{{ $key }}-title">
    <h2 id="market-{{ $key }}-title">{{ $m['name'] }}</h2>
    <p><strong>@if($m['open'] === 0)Nobody can order from there.@elseif($m['of'] === 1)People there can order now.@else People in {{ $m['open'] }} of {{ $m['of'] }} countries can order now.@endif</strong>@if($m['open'] > 0 && $m['missing'] !== []) But something is missing.@endif</p>
    @if($m['missing'] !== [])<h3>Still missing</h3><ul>@foreach($m['missing'] as [$what, $to])<li>{{ $what }}@if($to) <a href="{{ route($to) }}">Fill it in<span class="sr-only">: {{ $what }}</span></a>@endif</li>@endforeach</ul>
    @else<p>Everything this page asks for is there.</p>@endif
    <form method="post" action="{{ route('admin.shop.countries.market', $key) }}">@csrf <button name="open" value="0">Close<span class="sr-only"> {{ $m['name'] }}</span></button> <button name="open" value="1">Open<span class="sr-only"> {{ $m['name'] }}</span></button> <span class="muted">Open works only where you have a delivery price.</span></form>
    <details @if($errors->any() && old('market') === $key) open @endif><summary>Who checked it</summary>
    <form method="post" action="{{ route('admin.shop.countries.facts', $key) }}">@csrf @method('PUT')<input type="hidden" name="market" value="{{ $key }}">
        @foreach(['tax' => 'Tax adviser', 'law' => 'Lawyer'] as $what => $who)<div class="field-pair"><label>{{ $who }}<input name="{{ $what }}" maxlength="120" value="{{ old('market') === $key ? old($what) : ($facts[$what] ?? '') }}"></label><label>Checked on<input type="date" name="{{ $what }}_on" max="{{ now()->toDateString() }}" value="{{ old('market') === $key ? old($what.'_on') : ($facts[$what.'_on'] ?? '') }}"></label></div>@endforeach
        @if($key === 'DE')<label>Your number in the packaging register LUCID<input name="packaging" maxlength="40" value="{{ old('market') === $key ? old('packaging') : ($facts['packaging'] ?? '') }}"></label>@endif
        <button>Save</button></form></details>
</section>
@endforeach
<form class="panel" method="post" action="{{ route('admin.shop.countries.update') }}">@csrf @method('PUT') <h2>All closed countries</h2>
    <label>Nobody can order from here, also when you have a delivery price<textarea name="countries" rows="4">{{ old('countries', implode(', ', $closed)) }}</textarea></label>
    <p class="muted">English names with commas between them, or EU for the whole European Union. Downloads are not posted, so this does not stop them. An order that is already made stays.</p>
    <button class="primary">Save</button></form>
@endsection
