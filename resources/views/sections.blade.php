@extends('layouts.public')
@section('title', 'All sections | '.config('app.name'))
@section('description', 'Every section of '.config('app.name').', as in the site navigation.')
@section('schema')@include('partials.json-ld', ['data' => app(\App\Services\Seo\SchemaBuilder::class)->collectionPage(route('sections'), 'All sections', 'Every section of '.config('app.name').', as in the site navigation.', [['name' => 'Home', 'item' => route('home')], ['name' => 'All sections', 'item' => route('sections')]])])@endsection
@section('content')
<header class="section-hero">
    <div class="kicker">The Naija Mirror / Sections</div>
    <h1>All sections</h1>
</header>
{{-- Every header entry with its second-row links (config/navigation.php): no page is out of reach. --}}
<div class="sections-index">
    @foreach($groups as $group)
        <section id="{{ $group['key'] }}" aria-labelledby="sections-{{ $group['key'] }}">
            <h2 id="sections-{{ $group['key'] }}"><a href="{{ $group['url'] }}">{{ $group['label'] }}</a></h2>
            @if($group['sub'] !== [])
                <ul>
                    @foreach($group['sub'] as $item)<li><a href="{{ $item['url'] }}">{{ $item['label'] }}</a></li>@endforeach
                </ul>
            @endif
        </section>
    @endforeach
    {{-- Editorial sections (config/editorial_sections.php): only those that have opened, so no link leads to an empty page. --}}
    @php($openEditorial = \App\Support\EditorialSections::open())
    @if($openEditorial !== [])
        <section id="editorial" aria-labelledby="sections-editorial">
            <h2 id="sections-editorial">Editorial sections</h2>
            <ul>
                @foreach($openEditorial as $editorialSlug)<li><a href="{{ \App\Support\EditorialSections::url($editorialSlug) }}">{{ \App\Support\EditorialSections::get($editorialSlug)['title'] }}</a></li>@endforeach
            </ul>
        </section>
    @endif
</div>
@endsection
