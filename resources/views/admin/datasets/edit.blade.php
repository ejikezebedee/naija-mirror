@extends('layouts.admin')
@section('title', $dataset->title)
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Data journalism / Dataset</div><h1>{{ $dataset->title }}</h1>
        <p><span class="pill">{{ $dataset->isPublished() ? 'Published' : 'Draft' }}</span> {{ number_format($dataset->row_count) }} rows · {{ count($dataset->columns) }} columns
            @if($dataset->isPublished()) · <a href="{{ route('data.show', $dataset->slug) }}">Public page ↗</a>@endif</p></div>
    <a href="{{ route('admin.datasets') }}">← All datasets</a>
</div>

@if($canPublish)
<section class="panel">
    @if($dataset->isPublished())
        <form method="post" action="{{ route('admin.datasets.unpublish', $dataset) }}">@csrf<button>Take off the website</button> <span class="muted">Its page and its charts in stories disappear.</span></form>
    @else
        <form method="post" action="{{ route('admin.datasets.publish', $dataset) }}">@csrf<button class="primary">Publish</button> <span class="muted">Check the numbers, source and method first: the page, the CSV and the charts in stories become public.</span></form>
    @endif
</section>
@endif

<section class="panel" aria-labelledby="ds-charts">
    <h2 id="ds-charts">Charts</h2>
    @foreach($dataset->charts as $chart)
        <div class="data-admin-chart">
            <p><strong>Embed code:</strong> <code>{{ $chart->embedCode() }}</code> <span class="muted">(a line on its own in the story)</span></p>
            {!! $previews[$chart->id] ?? '' !!}
            <details><summary>Edit or remove this chart</summary>
                <form method="post" action="{{ route('admin.datasets.charts.update', [$dataset, $chart]) }}">@csrf @method('put')
                    @include('admin.datasets.partials.chart-fields', ['chart' => $chart])
                    <button>Save chart</button>
                </form>
                <form method="post" action="{{ route('admin.datasets.charts.destroy', [$dataset, $chart]) }}">@csrf @method('delete')<button>Remove chart</button></form>
            </details>
        </div>
    @endforeach
    <details @if($dataset->charts->isEmpty()) open @endif><summary><strong>Add a chart</strong></summary>
        <form method="post" action="{{ route('admin.datasets.charts.store', $dataset) }}">@csrf
            @include('admin.datasets.partials.chart-fields', ['chart' => null])
            <button class="primary">Add chart</button>
        </form>
    </details>
</section>

<details class="panel"><summary><strong>Edit details or replace the data</strong></summary>
    <form method="post" action="{{ route('admin.datasets.update', $dataset) }}" enctype="multipart/form-data">@csrf @method('put')
        @include('admin.datasets.partials.details', ['dataset' => $dataset])
        <label class="check"><input type="hidden" name="decimal_comma" value="0"><input type="checkbox" name="decimal_comma" value="1" @checked($dataset->decimal_comma)> Numbers use a decimal comma (1.234,5 means one thousand two hundred and thirty-four point five)</label>
        <label>Replace the data with a new CSV (optional; keep the same columns)<input type="file" name="csv" accept=".csv,text/csv"></label>
        <button>Save</button>
    </form>
</details>

<section class="panel" aria-labelledby="ds-preview">
    <h2 id="ds-preview">Data preview</h2>
    <div class="table-scroll"><table>
        <thead><tr>@foreach($dataset->columns as $i => $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
        <tbody>@foreach(array_slice($dataset->rows, 0, 20) as $row)<tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
    </table></div>
    @if($dataset->row_count > 20)<p class="muted">First 20 of {{ number_format($dataset->row_count) }} rows.</p>@endif
</section>
@endsection
