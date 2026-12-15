@extends('layouts.public')
@section('title', 'Evidence centre | Accountability | '.config('app.name'))
@section('description', 'The official documents and sources behind every entry in the Government Accountability Centre.')
@section('canonical', route('accountability.evidence'))
@section('robots', \App\Support\Robots::for($sources->isNotEmpty() || $official->isNotEmpty()))
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page acc-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('accountability') }}">Accountability</a> &rsaquo; <span>Evidence centre</span></nav>
    <header class="section-hero"><p class="kicker">Sources</p><h1>Evidence centre</h1>
        <p class="standfirst">Every project, promise and budget line here rests on official records. These are the documents, with the entry each one supports.</p></header>

    @if($official->isEmpty() && $sources->isEmpty())
        <p>No verified entries yet.</p>
    @else
    <div class="table-scroll"><table class="acc-table">
        <thead><tr><th scope="col">Source</th><th scope="col">Supports</th><th scope="col">Retrieved</th></tr></thead>
        <tbody>
        @foreach($official as $item)
            <tr><td><a href="{{ $item['url'] }}" rel="noopener noreferrer external">{{ parse_url($item['url'], PHP_URL_HOST) ?: $item['url'] }}</a> <span class="muted">official page</span></td>
                <td><a href="{{ $item['record']->url() }}">{{ $item['record']->title }}</a></td><td>—</td></tr>
        @endforeach
        @foreach($sources as $source)
            <tr><td>@if($source->url)<a href="{{ $source->url }}" rel="noopener noreferrer external">{{ $source->source_name }}</a>@else{{ $source->source_name }}@endif @if($source->document_title)<br><span class="muted">{{ $source->document_title }}</span>@endif</td>
                <td><a href="{{ $source->sourceable->url() }}">{{ $source->sourceable->title }}</a></td>
                <td>{{ $source->retrieved_on?->format('j M Y') }}</td></tr>
        @endforeach
        </tbody>
    </table></div>
    @endif
</article>
@endsection
