@extends('layouts.public')
@php($person = $story->storyteller)
@php($spoken = in_array($story->language, ['en', 'pcm'], true) && \App\Models\Setting::get('features.listen', true))
@section('title', $story->title.' | Storytellers | '.config('app.name'))
@section('description', $story->teaser())
@section('canonical', $story->url())
@section('robots', \App\Support\Robots::for(true))
@section('ogtype', 'article')
@section('schema')@include('partials.json-ld', ['data' => \App\Support\StoryRoom::storySchema($story)])@endsection
@section('content')
@include('storytellers._css')
<article class="article-page tale-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('storytellers') }}">Storytellers</a> &rsaquo; <a href="{{ $person->url() }}">{{ $person->name }}</a></nav>
    <p class="tale-label" role="note" data-listen-part>{{ $story->label() }}</p>
    <h1 lang="{{ $story->language }}" dir="auto" data-listen-part>{{ $story->title }}</h1>
    @if($story->summary)<p class="standfirst" lang="{{ $story->language }}" dir="auto" data-listen-part>{{ $story->summary }}</p>@endif
    <div class="byline">@include('storytellers._face')<span>Told by <a href="{{ $person->url() }}">{{ $person->name }}</a>@if($person->place), {{ $person->place }}@endif<br><time datetime="{{ $story->published_at->toAtomString() }}">{{ $story->published_at->setTimezone(config('site.display_timezone'))->format('j F Y') }}</time></span></div>
    @if($spoken)
        <p class="listen" data-listen hidden><button type="button" data-listen-play><span data-state="play">Listen to this story</span><span data-state="pause" hidden>Pause</span><span data-state="resume" hidden>Continue</span></button><button type="button" data-listen-stop hidden>Stop</button></p>
        @push('head')<script src="{{ asset('assets/listen.js') }}?v={{ $assetVersion }}" defer></script>@endpush
    @endif
    @if($photo = $story->photo())
        <figure class="lead-figure">
            {!! \App\Services\Content\Renderers\MediaImageRenderer::picture($photo, (string) $story->picture_alt, '(min-width: 900px) 810px, calc(100vw - 32px)', false, true) !!}
            @if($story->picture_credit)<figcaption><span class="credit">{{ $story->picture_credit }}</span></figcaption>@endif
        </figure>
    @endif
    @if($story->youtube_id){!! \App\Support\YouTube::placeholder($story->youtube_id, $story->title) !!}@endif
    <div class="article-body" lang="{{ $story->language }}" data-article-body>{!! $story->html() !!}</div>
    @include('storytellers._share')
    <p class="tale-ask">Is this your story, or are you in it? <a href="{{ route('contact', ['category' => 'privacy']) }}">Ask us to change or remove it</a>.</p>
</article>
@if($more->isNotEmpty())
    <section class="tale-shelf" aria-labelledby="more-tales">
        <div class="room-head"><h2 id="more-tales">More from the Storytellers</h2><a class="room-more" href="{{ route('storytellers') }}">All stories</a></div>
        <div class="tale-grid">@foreach($more as $item)@include('storytellers._card')@endforeach</div>
    </section>
@endif
@include('storytellers._call')
@endsection
