@extends('layouts.public')
@php($summary = $person->summary())
@section('title', $person->name.' · Storytellers | '.config('app.name'))
@section('description', $summary)
@section('canonical', $person->url())
@section('robots', \App\Support\Robots::for(true))
@section('schema')@include('partials.json-ld', ['data' => \App\Support\StoryRoom::personSchema($person, $summary)])@endsection
@section('content')
@include('storytellers._css')
<nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('storytellers') }}">Storytellers</a> &rsaquo; <span>{{ $person->name }}</span></nav>
<header class="tale-person">@include('storytellers._face')<div><h1 dir="auto">{{ $person->name }}</h1>@if($person->place)<p class="tale-by">{{ $person->place }}</p>@endif</div></header>
@if($person->about)<p class="tale-about" dir="auto">{!! nl2br(e($person->about), false) !!}</p>@endif
<section aria-labelledby="person-tales">
    <div class="room-head"><h2 id="person-tales">{{ $stories->count() === 1 ? 'One story' : $stories->count().' stories' }}</h2></div>
    <div class="tale-grid">@foreach($stories as $item)@include('storytellers._card')@endforeach</div>
</section>
@include('storytellers._call')
@endsection
