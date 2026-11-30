@extends('layouts.public')
@section('title',$title.' | '.config('app.name'))
@section('description',$category?->description??$title)
@section('canonical',$category?$category->url().($articles->currentPage()>1?'?page='.$articles->currentPage():''):$articles->url($articles->currentPage()))
@section('robots',config('site.indexable')&&!request()->routeIs('search')?'index,follow':'noindex,nofollow')
@section('content')
<header class="section-hero"><div class="kicker">The Naija Mirror / {{ $category?->parent?->name??'Sections' }}</div><h1>{{ $title }}</h1>@if($category)<p>{{ $category->description }}</p>@if($category->children->count())<nav class="topic-nav" aria-label="Political topics">@foreach($category->children as $topic)<a href="{{ $topic->url() }}">{{ $topic->name }}</a>@endforeach</nav>@endif @endif</header><div class="story-grid">@forelse($articles as $item)@include('partials.card')@empty<p>No published articles yet.</p>@endforelse</div>{{ $articles->links() }}
@endsection
