@extends('layouts.public')
@section('title', $title.' | '.config('app.name'))
@section('description', $summary)
@section('canonical', url()->current())
@section('robots', \App\Support\Robots::for((bool) $html))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('AboutPage', url()->current(), $title, $summary, [['name' => 'Home', 'item' => route('home')], ['name' => $title, 'item' => url()->current()]], $updated ?? null)])@endsection
@section('content')
<article class="about-page">
    <header class="about-hero{{ $photo ? '' : ' no-photo' }}">
        <div class="about-words">
            <h1>{{ $title }}</h1>
            @if($headline)<p class="about-headline">{{ $headline }}</p>@endif
            @if($photo && $masthead['editor'])<p class="about-name"><strong>{{ $masthead['editor'] }}</strong>Editor-in-chief</p>@endif
            @include('partials.youtube-button')
        </div>
        @if($photo)<div class="about-photo">{!! \App\Services\Content\Renderers\MediaImageRenderer::picture($photo, $photo->alt ?: (string) $masthead['editor'], '(min-width: 901px) 560px, calc(100vw - 32px)', false, true) !!}</div>@endif
    </header>
    <div class="about-text">
        @include('pages.partials.updated')
        @if($html)
            <div class="article-body">{!! $html !!}</div>
        @else
            <p class="standfirst">{{ $summary }}</p>
            <div class="notice" role="note">The full text of this page has not yet been approved by the publisher. It will be published before launch.</div>
        @endif
        @include('pages.partials.masthead')
    </div>
</article>
@include('partials.member-panel')
@endsection
