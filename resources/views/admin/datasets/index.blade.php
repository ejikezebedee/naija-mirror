@extends('layouts.admin')
@section('title', 'Datasets and charts')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Data journalism</div><h1>Datasets and charts</h1>
        <p>Upload a table as CSV, say where it comes from, draw charts from it, and put a chart in a story with a line containing only its code, for example <code>[chart:12]</code>. Charts only appear once the dataset is published.</p></div>
    <a href="{{ route('data') }}">Public data page ↗</a>
</div>
<details class="panel" @if($datasets->isEmpty() || $errors->any()) open @endif><summary><strong>Upload a dataset</strong></summary>
    <form method="post" action="{{ route('admin.datasets.store') }}" enctype="multipart/form-data">
        @csrf
        @include('admin.datasets.partials.details', ['dataset' => null])
        <label>CSV file (up to 2 MB, {{ number_format(\App\Services\Data\CsvImporter::MAX_ROWS) }} rows and {{ \App\Services\Data\CsvImporter::MAX_COLUMNS }} columns; first row = column names)<input type="file" name="csv" accept=".csv,text/csv" required></label>
        <button class="primary">Upload</button>
    </form>
</details>
@if($datasets->isNotEmpty())
<div class="table-scroll panel"><table>
    <thead><tr><th scope="col">Dataset</th><th scope="col">Status</th><th scope="col">Rows</th><th scope="col">Charts</th><th scope="col">Source</th><th scope="col">Updated</th></tr></thead>
    <tbody>@foreach($datasets as $d)<tr><td><a href="{{ route('admin.datasets.edit', $d) }}">{{ $d->title }}</a></td><td>{{ $d->isPublished() ? 'Published' : 'Draft' }}</td>
        <td>{{ number_format($d->row_count) }}</td><td>{{ $d->charts_count }}</td><td>{{ $d->source_name }}</td><td>{{ $d->updated_at->diffForHumans() }}</td></tr>@endforeach</tbody>
</table></div>
@endif
@endsection
