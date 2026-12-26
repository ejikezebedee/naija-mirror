@extends('layouts.admin')
@section('title', 'Size tables')
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop') }}">Shop</a></div><h1>Size tables</h1><p>Type a table once and use it for every product it fits. Take the numbers from your supplier or measure them yourself.</p></div></div>
@include('admin.shop.legal-links')
@foreach([...$charts, new \App\Models\SizeChart(['columns' => [], 'sizes' => []])] as $chart)
@php($mine = (string) old('which') === (string) $chart->id)
<details class="panel" @if($mine && $errors->any() || $charts->isEmpty()) open @endif><summary>{{ $chart->exists ? $chart->name.' ('.$chart->labels_count.' '.($chart->labels_count === 1 ? 'product' : 'products').')' : 'A new table' }}</summary>
<form method="post" action="{{ $chart->exists ? route('admin.shop.sizes.update', $chart) : route('admin.shop.sizes.store') }}">@csrf @if($chart->exists) @method('PUT') @endif
    <input type="hidden" name="which" value="{{ $chart->id }}">
    <label>Name, only you see it<input name="name" required maxlength="120" value="{{ $mine ? old('name') : $chart->name }}"></label>
    <label>What was measured<select name="measured" required><option value="">Choose</option>@foreach(\App\Models\SizeChart::MEASURED as $key => $name)<option value="{{ $key }}" @selected(($mine ? old('measured') : $chart->measured) === $key)>{{ $name }}</option>@endforeach</select></label>
    <label>The table<textarea name="table" rows="8" required maxlength="6000" spellcheck="false" aria-describedby="how-{{ $chart->id }}">{{ $mine ? old('table') : ($chart->exists ? $chart->text() : '') }}</textarea></label>
    <p class="muted" id="how-{{ $chart->id }}">First line: the names of the columns, with a semicolon between them. Then one size on each line, written exactly like the size of the product. Write “(cm)” or “(in)” after a measurement: buyers then read both. Other columns, like EU, UK or US sizes, are shown as you write them. You can also paste a table from Excel.</p>
    <label>A sentence below the table (optional)<input name="note" maxlength="300" value="{{ $mine ? old('note') : $chart->note }}"></label>
    <button class="primary">Save</button>
</form>
@if($chart->exists)<form method="post" action="{{ route('admin.shop.sizes.destroy', $chart) }}">@csrf @method('DELETE')<button>Delete this table</button></form>@endif
</details>
@endforeach
@endsection
