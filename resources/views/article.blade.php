@extends('layouts.public')
@section('title',($article->seo_title?:$article->title).' | '.config('app.name'))
@section('description',$article->seo_description?:$article->excerpt)
@section('canonical',$article->url())
@section('robots',!empty($preview)||!$article->indexable||!config('site.indexable')?'noindex,nofollow':'index,follow,max-image-preview:large')
@section('ogtype','article')
@section('social')@if($article->imageUrl())<meta property="og:image" content="{{ $article->imageUrl() }}">@endif @endsection
@section('schema')@if($schema)<script type="application/ld+json">{!! json_encode($schema,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) !!}</script>@endif @endsection
@section('content')
@if(!empty($preview))<div class="notice">Private newsroom preview · Not public</div>@endif
<article class="article-page"><nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('home') }}">Home</a> / <a href="{{ $article->category->url() }}">{{ $article->category->name }}</a></nav><div class="kicker">{{ $article->kind }}</div><h1>{{ $article->title }}</h1><p class="standfirst">{{ $article->excerpt }}</p><div class="byline">By <a href="{{ route('author',$article->author) }}">{{ $article->author->name }}</a> · {{ $article->publish_at?->format('j F Y, H:i')??'Unpublished' }} UTC · {{ $article->readingMinutes() }} min read</div>@if($article->imageUrl())<figure><img src="{{ $article->imageUrl() }}" width="800" height="480" alt="Editorial illustration"><figcaption>Illustration · The Naija Mirror</figcaption></figure>@endif<div class="article-body">@foreach($article->paragraphs() as $paragraph)<p>{{ $paragraph }}</p>@endforeach</div>@if($article->sources)<section class="source-box"><h2>Sources and references</h2><p class="preserve">{{ $article->sources }}</p></section>@endif @if($article->correction)<section class="source-box"><h2>Correction / update</h2><p class="preserve">{{ $article->correction }}</p></section>@endif</article>@if($related->count())<div class="section-heading"><h2>Related reporting</h2></div><div class="story-grid">@foreach($related as $item)@include('partials.card')@endforeach</div>@endif
@endsection
