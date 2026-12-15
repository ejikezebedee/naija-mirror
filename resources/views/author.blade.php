@extends('layouts.public')
@php
    $desk = $author->isCollectiveByline();
    $pageNo = $articles->currentPage();
    // Only links that lead to no movement's website and no page a story shows unlinked (MV-10; ProfileLinks).
    $profileLinks = \App\Services\Newsroom\ProfileLinks::shown($author);
    // Built from the profile's own address, never the request's (a differently-cased address must not be canonical).
    $canonical = $author->publicUrl().($pageNo > 1 ? '?page='.$pageNo : '');
    $deskText = $desk ? $author->name.' is the shared byline of The Naija Mirror’s newsroom desk, not an individual journalist. How we report, check and correct our stories is set out in our editorial policy.' : null;
    // A newsroom desk is an Organization (part of the publisher), never a Person: no individual stands behind the byline.
    $profileSchema = ['@context' => 'https://schema.org', '@type' => 'ProfilePage', 'url' => $canonical, 'mainEntity' => array_filter($desk
        ? ['@type' => 'Organization', 'name' => $author->name, 'description' => $author->bio ?: $deskText, 'url' => $author->publicUrl(), 'parentOrganization' => ['@id' => url('/').'#publisher']]
        : ['@type' => 'Person', 'name' => $author->name, 'jobTitle' => $author->job_title, 'description' => $author->bio, 'url' => $author->publicUrl(), 'sameAs' => app(\App\Services\Seo\SchemaBuilder::class)->sameAs(array_column($profileLinks, 'url')) ?: null, 'worksFor' => ['@id' => url('/').'#publisher']])];
@endphp
@section('title', $author->name.($author->job_title ? ', '.$author->job_title : '').($pageNo > 1 ? ' · Page '.$pageNo : '').' | '.config('app.name'))
@section('description', ($author->bio ? \Illuminate\Support\Str::limit($author->bio, 150) : ($desk ? \Illuminate\Support\Str::limit($deskText, 150) : 'Reporting by '.$author->name.' for The Naija Mirror.')).($pageNo > 1 ? ' Page '.$pageNo.'.' : ''))
@section('canonical', $canonical)
@section('ogtype', 'profile')
@section('schema')<script type="application/ld+json">{!! json_encode($profileSchema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>@endsection
@section('content')
<header class="section-hero author-hero">
    <div class="kicker">The Naija Mirror / {{ $desk ? 'Our newsroom' : 'Our journalists' }}</div>
    <h1>{{ $author->name }}</h1>
    @if($author->job_title)<p class="standfirst">{{ $author->job_title }}</p>@endif
    @if($author->bio)<p class="preserve">{{ $author->bio }}</p>@endif
    @if($desk)
        @unless($author->bio)<p>{{ $deskText }}</p>@endunless
        <p>Who runs The Naija Mirror and how to report a mistake: <a href="{{ route('about') }}#masthead">masthead</a>, <a href="{{ route('policy') }}">editorial policy</a>, <a href="{{ route('corrections') }}">corrections</a>, <a href="{{ route('contact') }}">contact</a>.</p>
    @endif
    @if($author->public_email || $profileLinks !== [])
        <ul class="inline-list">
            @if($author->public_email)<li><a href="mailto:{{ $author->public_email }}">{{ $author->public_email }}</a></li>@endif
            @foreach($profileLinks as $link)<li><a href="{{ $link['url'] }}" rel="me noopener">{{ $link['label'] }}</a></li>@endforeach
        </ul>
    @endif
</header>
<div class="section-heading"><h2>Latest from {{ $author->name }}</h2></div>
<div class="story-grid">@foreach($articles as $item)@include('partials.card')@endforeach</div>
{{ $articles->links() }}
@endsection
