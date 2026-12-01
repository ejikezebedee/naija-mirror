@extends('layouts.public')
@section('title', $dataset->title.' | Data | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit($dataset->summary ?: 'Dataset from '.$dataset->source_name.', with sources and method.', 155))
@section('canonical', route('data.show', $dataset->slug))
@section('content')
<article class="article-page data-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('data') }}">Data</a> &rsaquo; <span>{{ $dataset->title }}</span></nav>
    <header>
        <p class="kicker">Dataset</p>
        <h1>{{ $dataset->title }}</h1>
        @if($dataset->summary)<p class="standfirst preserve">{{ $dataset->summary }}</p>@endif
        <p class="byline">Published {{ $dataset->published_at?->format('j F Y') }} · last updated {{ $dataset->updated_at->format('j F Y') }} · {{ number_format($dataset->row_count) }} rows</p>
    </header>

    @foreach($charts as $chart){!! $chart !!}@endforeach

    <section class="source-box" aria-labelledby="data-source">
        <h2 id="data-source">Source and method</h2>
        <p><strong>Source:</strong> @if($dataset->source_url)<a href="{{ $dataset->source_url }}" rel="noopener noreferrer">{{ $dataset->source_name }}</a>@else{{ $dataset->source_name }}@endif</p>
        @if($dataset->licence)<p><strong>Licence:</strong> {{ $dataset->licence }}</p>@endif
        @if($dataset->methodology)<p class="preserve">{{ $dataset->methodology }}</p>@endif
        <p><a class="primary" href="{{ route('data.csv', $dataset->slug) }}" download>Download the data (CSV)</a></p>
    </section>

    <section aria-labelledby="data-table">
        <h2 id="data-table">The numbers</h2>
        <div class="table-scroll"><table class="data-table">
            <thead><tr>@foreach($dataset->columns as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
            <tbody>@foreach(array_slice($dataset->rows, 0, 200) as $row)<tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
        </table></div>
        @if($dataset->row_count > 200)<p class="muted">The first 200 of {{ number_format($dataset->row_count) }} rows. The download has all of them.</p>@endif
    </section>
</article>
@endsection
