@extends('layouts.public')
@php($summary = 'People from Nigeria and Nigerians abroad tell their own stories: memories, folktales, family and village history.')
@php($page = $stories->currentPage())
@php($here = $page > 1 ? $stories->url($page) : route('storytellers'))
@section('title', 'Storytellers'.($page > 1 ? ' · Page '.$page : '').' | '.config('app.name'))
@section('description', $summary)
@section('canonical', $here)
@section('robots', \App\Support\Robots::for($stories->total() > 0))
@section('schema')@include('partials.json-ld', ['data' => \App\Support\StoryRoom::listSchema($here, $summary, $stories->items())])@endsection
@push('head')
    @if($stories->previousPageUrl())<link rel="prev" href="{{ $stories->previousPageUrl() }}">@endif
    @if($stories->nextPageUrl())<link rel="next" href="{{ $stories->nextPageUrl() }}">@endif
@endpush
@section('content')
@include('storytellers._css')
@php($first = $page === 1 ? $stories->getCollection()->first() : null)
@php($rest = $first ? $stories->getCollection()->slice(1) : $stories->getCollection())
<header class="room-title"><h1>Storytellers</h1></header>
<p class="tale-intro">{{ $summary }} These are personal stories, not our news reporting.</p>
@if($first)
    <section class="tale-lead{{ $first->photo() ? ' has-picture' : '' }}" aria-label="Newest story">
        <div>
            <span class="tale-kind">{{ $first->kindLabel() }}</span>
            <h2 dir="auto"><a href="{{ $first->url() }}">{{ $first->title }}</a></h2>
            <p class="tale-teaser" dir="auto">{{ $first->teaser(260) }}</p>
            <p class="tale-by">Told by <a href="{{ $first->storyteller->url() }}">{{ $first->teller() }}</a>@if($first->tellerPlace() !== ''), {{ $first->tellerPlace() }}@endif</p>
        </div>
        @if($first->photo()){!! \App\Services\Content\Renderers\MediaImageRenderer::picture($first->photo(), (string) $first->picture_alt, '(min-width: 1200px) 560px, (min-width: 700px) 48vw, calc(100vw - 32px)', false, true) !!}@endif
    </section>
@endif
@if($rest->isNotEmpty())
    <section class="tale-shelf" aria-labelledby="more-tales">
        <div class="room-head"><h2 id="more-tales">{{ $first ? 'More stories' : 'Stories' }}</h2></div>
        <div class="tale-grid">@foreach($rest as $item)@include('storytellers._card')@endforeach</div>
    </section>
@elseif(! $first)
    <p class="room-empty">The first story will appear here as soon as it is published.</p>
@endif
{{ $stories->links() }}
@if($people->isNotEmpty())
    <section class="tale-shelf" aria-labelledby="tale-people">
        <div class="room-head"><h2 id="tale-people">The storytellers</h2></div>
        <ul class="tale-people">
            @foreach($people as $person)
                <li><a href="{{ $person->url() }}">@include('storytellers._face')<span><strong>{{ $person->name }}</strong>@if($person->place)<span>{{ $person->place }}</span>@endif</span></a></li>
            @endforeach
        </ul>
    </section>
@endif
@include('storytellers._call')
@endsection
