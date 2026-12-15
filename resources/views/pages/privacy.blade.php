@extends('layouts.public')
@section('title', $title.' | '.config('app.name'))
@section('description', $summary)
@section('canonical', route('privacy'))
@section('robots', \App\Support\Robots::for((bool) $html))
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->webPage('WebPage', route('privacy'), $title, $summary, [['name' => 'Home', 'item' => route('home')], ['name' => $title, 'item' => route('privacy')]], $updated ?? null)])@endsection
@section('content')
<article class="article-page">
    <h1>{{ $title }}</h1>
    @include('pages.partials.updated')
    <section class="source-box page-links" aria-labelledby="controller-title">
        <h2 id="controller-title" class="serif">Who is responsible for your information</h2>
        @if($controller['name'])
            <p>The publisher responsible for this website and for the processing described here is <strong>{{ $controller['name'] }}</strong>@if($controller['registration']) ({{ $controller['registration'] }})@endif.</p>
            @if($controller['address'])<p class="preserve">{{ $controller['address'] }}</p>@endif
        @else
            <p>This website is published by The Naija Mirror. The publisher’s full legal name and postal address will be added here.</p>
        @endif
        <p>Privacy questions and requests:
            @if($controller['email'])<a href="mailto:{{ $controller['email'] }}">{{ $controller['email'] }}</a>, or @endif
            our <a href="{{ route('contact', ['category' => 'privacy']) }}">contact form</a> (choose “Privacy request”).</p>
    </section>
    <section class="article-body">
        <h2>Reader sign-in</h2>
        <p>Reading is free without an account. If you choose to sign in, we use your email address to send a single-use code that expires after ten minutes. A session cookie keeps you signed in on this browser.</p>
        <p>Your reader profile stores a one-way identifier derived from your email, the date you joined and the last display name you submitted with a comment. Approved comments and their display names are public. Signing in does not subscribe you to a newsletter.</p>
        <p>To request removal of your reader profile, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>.</p>
    </section>
    @include('pages.partials.visitor-stats')
    @if($html)
        <div class="article-body">{!! $html !!}</div>
    @else
        <p class="standfirst">{{ $summary }}</p>
        <div class="notice" role="note">The full text of this notice has not yet been approved by the publisher.</div>
    @endif
</article>
@endsection
