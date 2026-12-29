@extends('layouts.public')
@php($name = \App\Support\TransferMirror::NAME)
@section('title', $name.': football transfers and African football | '.config('app.name'))
@section('description', \App\Support\TransferMirror::INTRODUCTION)
@section('canonical', route('football'))
@section('robots', \App\Support\Robots::for($lead !== null))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->collectionPage(route('football'), $name, \App\Support\TransferMirror::INTRODUCTION, [['name' => 'Home', 'item' => route('home')], ['name' => $category->parent->name, 'item' => $category->parent->url()], ['name' => $name, 'item' => route('football')]], $lead ? collect([$lead])->concat(collect($shelves)->flatten(1)) : [])])@endsection
@push('head')<link rel="alternate" type="application/rss+xml" title="{{ $name }} | {{ config('app.name') }}" href="{{ route('section.feed', $category->slug) }}">@endpush
@section('content')
@include('football._head', ['format' => null])
@php($square = true)
@if($lead === null)
    <p class="tm-empty">No football story has been published here yet. The first one will appear on this page.</p>
@else
    <section class="tm-lead" aria-label="Newest story" data-area="Transfer Mirror: Newest">
        @include('partials.lead-block', ['side' => collect(), 'level' => 2, 'eager' => true, 'mediaSizes' => \App\Support\ImageSizes::FOOTBALL_LEAD_WIDE])
        @include('partials.transfer-facts', ['article' => $lead, 'locked' => \App\Support\Members::locks($lead)])
    </section>
    {{-- Shelves with one or two stories stand side by side; a full one takes the row. --}}
    <div class="tm-shelves">
    @foreach($shelves as $slug => $items)
        @php($shelfName = \App\Support\TransferMirror::FORMATS[$slug][0] ?? 'More football')
        <section class="tm-shelf tm-shelf-{{ $slug ?: 'more' }}{{ $items->count() < 3 && ! in_array($slug, [\App\Support\TransferMirror::SEALED, \App\Support\TransferMirror::RADAR], true) ? ' holds-'.$items->count() : '' }}" aria-labelledby="tm-{{ $slug ?: 'more' }}" data-area="Transfer Mirror: {{ $shelfName }}">
            <div class="tm-shelf-head">
                @if($slug === \App\Support\TransferMirror::SEALED)
                    <h2 id="tm-{{ $slug }}" translate="no"><a href="{{ route('football.format', $slug) }}">DEAL SEALED!</a></h2>
                @else
                    <h2 id="tm-{{ $slug ?: 'more' }}"><a href="{{ route('football.format', $slug ?: 'latest') }}">{{ $shelfName }}</a></h2>
                @endif
                @if($slug === \App\Support\TransferMirror::RADAR)<p><strong>These are reports, not confirmed deals.</strong> The sign shows how far each one is said to be.</p>
                @elseif($slug !== '')<p>{{ \App\Support\TransferMirror::FORMATS[$slug][1] }}</p>@endif
            </div>
            @if($slug === \App\Support\TransferMirror::SEALED)@include('football._sealed', ['level' => 3])
            @elseif($slug === \App\Support\TransferMirror::RADAR)@include('football._radar', ['level' => 3])@include('partials.transfer-key')
            @else<div class="card-row">@foreach($items as $item)@include('partials.news-card')@endforeach</div>@endif
        </section>
    @endforeach
    </div>
    <p class="tm-all"><a href="{{ route('football.format', 'latest') }}">See every story of {{ $name }}</a></p>
@endif
@include('partials.placement', ['slot' => 'listing-inline'])
@endsection
