@extends('layouts.public')
@section('title', $title.' | '.config('app.name'))
@section('description', $summary)
@section('robots', config('site.indexable') && $html ? 'index,follow' : 'noindex,follow')
@section('content')
<article class="article-page">
    <h1>{{ $title }}</h1>
    @if($html)
        <div class="article-body">{!! $html !!}</div>
    @else
        <p class="standfirst">{{ $summary }}</p>
        <div class="notice" role="note">The full text of this page has not yet been approved by the publisher. It will be published before launch.</div>
    @endif
</article>
@endsection
