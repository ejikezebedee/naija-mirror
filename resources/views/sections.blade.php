@extends('layouts.public')
@section('title', 'All sections | '.config('app.name'))
@section('description', 'Every section of '.config('app.name').', grouped as in the site menu.')
@section('content')
<header class="section-hero">
    <div class="kicker">The Naija Mirror / Sections</div>
    <h1>All sections</h1>
</header>
<div class="sections-index">
    @foreach($groups as $group)
        @isset($group['items'])
            <section id="{{ $group['key'] }}" aria-labelledby="sections-{{ $group['key'] }}">
                <h2 id="sections-{{ $group['key'] }}">{{ $group['label'] }}</h2>
                <ul>
                    @foreach($group['items'] as $item)<li><a href="{{ $item['url'] }}">{{ $item['label'] }}</a></li>@endforeach
                </ul>
            </section>
        @endisset
    @endforeach
    <section aria-labelledby="sections-main">
        <h2 id="sections-main">Main pages</h2>
        <ul>
            @foreach($groups as $group)
                @unless(isset($group['items']))<li><a href="{{ $group['url'] }}">{{ $group['label'] }}</a></li>@endunless
            @endforeach
        </ul>
    </section>
</div>
@endsection
