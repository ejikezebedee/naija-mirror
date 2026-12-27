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
        <p>Reading is free without an account. If you choose to sign in, we use your email address to send a single-use code that expires after ten minutes. A session cookie keeps you signed in on this browser.@if(\App\Services\Shop\Devices::ready()) So that you can see where you are signed in, and end it there, we keep the kind of browser and system, such as “Chrome on Android”, and the day it was last used. We delete this when you sign out, when the sign-in ends, or with your account.@endif</p>
        <p>Your reader profile stores a one-way identifier derived from your email, the date you joined and the last display name you submitted with a comment. Approved comments and their display names are public. Signing in does not subscribe you to a newsletter.</p>
        @if(\App\Services\Shop\Customers::ready())
        <p>You can change your name in your account. You can also keep up to five addresses there, so you do not type them again when you buy. We store them encrypted until you delete them.</p>
        <p>In your account you can download a copy of your profile, addresses, orders, membership and public comments, sign out on other devices, and delete the account. Deleting it removes your name and addresses. We keep payment records as long as accounting and tax rules require, and your comments stay. For anything else, such as a newsletter, a message you sent us, or having your comments removed, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>.</p>
        @else
        <p>To request removal of your reader profile, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>.</p>
        @endif
    </section>
    @if(\App\Support\Members::enabled())@include('pages.partials.membership-privacy')@endif
    {{ $shop }}
    @if($shopMissing)
    <section class="article-body" id="shop">
        <h2>The shop</h2>
        <p>The part about our shop cannot be shown right now. Please come back a little later, or ask us with the <a href="{{ route('contact', ['category' => 'privacy']) }}">contact form</a>.</p>
    </section>
    @endif
    @if(\App\Support\StoryRoom::formOpen())@include('pages.partials.storytellers-privacy')@endif
    <section class="article-body">
        <h2>Automatic translations</h2>
        <p>We use a local <a href="https://db-ip.com/">DB-IP</a> country database to estimate a language from your connection. In multilingual countries, we also use the languages requested by your browser. You can override this under Language. Your choice stays in this browser until you select Auto or clear site data.</p>
        <p>Our server translates page text and may keep translated fragments in memory for up to a day. We do not send your IP address or article text to an external translation service. Text you type in forms is excluded. Automatic translations can contain mistakes. The original English edition is authoritative.</p>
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
