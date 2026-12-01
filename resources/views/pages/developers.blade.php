@extends('layouts.public')
@section('title', 'Developers: public API | '.config('app.name'))
@section('description', 'The Naija Mirror public API: story summaries, sections, podcast episodes, election and accountability data as JSON.')
@section('canonical', route('developers'))
@section('content')
<article class="article-page page-links">
    <h1>Public API</h1>
    <p class="standfirst">Read-only JSON for apps, researchers and partners: published story summaries and links, sections, topics, writers, podcast episodes, breaking news, election records and the Government Accountability Centre's verified data.</p>
    <section class="source-box">
        <h2 class="serif">Start here</h2>
        <ul>
            <li>Specification (OpenAPI 3.1): <a href="{{ route('api.v1.openapi') }}">{{ route('api.v1.openapi') }}</a></li>
            <li>Latest stories: <a href="{{ route('api.v1.articles') }}">{{ route('api.v1.articles') }}</a></li>
            <li>Verified public projects: <a href="{{ route('api.v1.projects') }}">{{ route('api.v1.projects') }}</a></li>
        </ul>
        <h2 class="serif">Terms</h2>
        <ul>
            <li>No key needed. Up to 60 requests a minute per address; please cache responses.</li>
            <li>Credit "The Naija Mirror" and link to each item's <code>url</code>.</li>
            <li>Full article text is not part of the API. For syndication or licensing, <a href="{{ route('contact', ['category' => 'advertising']) }}">contact us</a>.</li>
            <li>Accountability and election data come from official sources shown on each record's page; check the page before republishing figures.</li>
        </ul>
    </section>
</article>
@endsection
