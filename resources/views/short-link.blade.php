{{-- What a chat app reads behind a short link (ShortLinkController): only the story's preview tags, the same as on its page. --}}
@php($retracted = $article->corrections->contains('type', 'retraction'))
@php($summary = $retracted ? config('app.name').' has retracted this story.' : ($article->seo_description ?: $article->excerpt))
@section('title', ($retracted ? \App\Support\ShortLink::headline($article) : $article->titleWithSign($article->seo_title)).' | '.config('app.name'))
@section('description', $summary)
@section('canonical', $article->url())
@section('ogtype', 'article')
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>@yield('title')</title>
<meta name="description" content="@yield('description')">
<link rel="canonical" href="{{ $article->url() }}">
@include('partials.social-meta', ['shareImage' => \App\Support\ShareImage::forArticle($article)])
</head>
<body>
<h1><a href="{{ $article->url() }}">{{ \App\Support\ShortLink::headline($article) }}</a></h1>
<p>{{ $summary }}</p>
</body>
</html>
