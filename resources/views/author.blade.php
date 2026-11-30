@extends('layouts.public')
@section('title', $author->name.($author->job_title ? ', '.$author->job_title : '').' | '.config('app.name'))
@section('description', $author->bio ? \Illuminate\Support\Str::limit($author->bio, 160) : 'Reporting by '.$author->name.' for The Naija Mirror.')
@section('canonical', $articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : $author->publicUrl())
@section('ogtype', 'profile')
@section('schema')<script type="application/ld+json">{!! json_encode(['@context' => 'https://schema.org', '@type' => 'ProfilePage', 'mainEntity' => array_filter(['@type' => 'Person', 'name' => $author->name, 'jobTitle' => $author->job_title, 'description' => $author->bio, 'url' => $author->publicUrl(), 'sameAs' => collect($author->profile_links ?? [])->pluck('url')->all() ?: null, 'worksFor' => ['@id' => url('/').'#publisher']])], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>@endsection
@section('content')
<header class="section-hero author-hero">
    <div class="kicker">The Naija Mirror / Our journalists</div>
    <h1>{{ $author->name }}</h1>
    @if($author->job_title)<p class="standfirst">{{ $author->job_title }}</p>@endif
    @if($author->bio)<p class="preserve">{{ $author->bio }}</p>@endif
    @if($author->public_email || !empty($author->profile_links))
        <ul class="inline-list">
            @if($author->public_email)<li><a href="mailto:{{ $author->public_email }}">{{ $author->public_email }}</a></li>@endif
            @foreach($author->profile_links ?? [] as $link)<li><a href="{{ $link['url'] }}" rel="me noopener">{{ $link['label'] }}</a></li>@endforeach
        </ul>
    @endif
</header>
<div class="section-heading"><h2>Latest from {{ $author->name }}</h2></div>
<div class="story-grid">@foreach($articles as $item)@include('partials.card')@endforeach</div>
{{ $articles->links() }}
@endsection
