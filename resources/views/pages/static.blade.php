@extends('layouts.public')
@section('title', $title.' | '.config('app.name'))
@section('description', $summary)
@section('canonical', url()->current())
@section('robots', config('site.indexable') && $html ? 'index,follow' : 'noindex,follow')
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage(request()->routeIs('about') ? 'AboutPage' : 'WebPage', url()->current(), $title, $summary, [['name' => 'Home', 'item' => route('home')], ['name' => $title, 'item' => url()->current()]], $updated ?? null)])@endsection
@section('content')
<article class="article-page">
    <h1>{{ $title }}</h1>
    @include('pages.partials.updated')
    @if($html)
        <div class="article-body">{!! $html !!}</div>
    @else
        <p class="standfirst">{{ $summary }}</p>
        <div class="notice" role="note">The full text of this page has not yet been approved by the publisher. It will be published before launch.</div>
    @endif
    @isset($masthead)@include('pages.partials.masthead')@endisset
</article>
@endsection
