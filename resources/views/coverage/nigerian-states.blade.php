{{-- Nigeria's 36 states and the FCT (config/nigeria.php): each links to its page; noindex until one state page has
     enough real reporting. The robots value is the shared one for indexable pages (App\Support\Robots::INDEX once the
     indexing-directives change is in). --}}
@extends('layouts.public')
@section('title', 'Nigeria: news by state | '.config('app.name'))
@section('description', 'Reporting from Nigeria’s 36 states and the Federal Capital Territory, by The Naija Mirror.')
@section('canonical', route('nigeria.states'))
@section('robots', config('site.indexable') && ! $noindex ? 'index,follow,max-image-preview:large,max-snippet:-1' : 'noindex,follow')
{{-- Structured data as on the coverage hubs (hub.blade.php): the page as a CollectionPage, and its trail Home > Nigeria > News by state. --}}
@php
    $statesDescription = 'Reporting from Nigeria’s 36 states and the Federal Capital Territory, by The Naija Mirror.';
    $crumbs = [
        ['name' => 'Home', 'item' => route('home')],
        ['name' => 'Nigeria', 'item' => route('country', 'nigeria')],
        ['name' => 'News by state', 'item' => route('nigeria.states')],
    ];
    $schema = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'CollectionPage', '@id' => route('nigeria.states').'#page', 'url' => route('nigeria.states'), 'name' => 'Nigeria: news by state', 'description' => $statesDescription,
            'isPartOf' => ['@type' => 'WebSite', 'url' => route('home'), 'name' => config('app.name')],
            'publisher' => ['@type' => 'NewsMediaOrganization', 'name' => config('app.name'), 'url' => route('home')]],
        ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1] + $c, $crumbs, array_keys($crumbs))],
    ]];
@endphp
@section('schema')<script type="application/ld+json">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>@endsection
@section('content')
<header class="section-hero">
    <div class="kicker">The Naija Mirror / <a href="{{ route('country', 'nigeria') }}">Nigeria</a></div>
    <h1>News by state</h1>
    <p>Nigeria’s 36 states and the Federal Capital Territory. Each page lists our published reporting from that state; the number is how many stories it has today.</p>
</header>
<ul class="state-list">
    @foreach($states as $state)
        <li><a href="{{ $state['url'] }}">{{ $state['name'] }}</a> <small>{{ $state['count'] === 0 ? 'no stories yet' : trans_choice(':count story|:count stories', $state['count']) }}</small></li>
    @endforeach
</ul>
@endsection
