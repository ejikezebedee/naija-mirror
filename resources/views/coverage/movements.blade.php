@extends('layouts.public')
@section('title', 'Autonomist Movements'.($articles->currentPage() > 1 ? ' · Page '.$articles->currentPage() : '').' | '.config('app.name'))
@section('description', 'Neutral, sourced reporting on separatist, autonomist and self-determination movements in Africa, with a reference list of '.$count.' movements by country. Inclusion is not endorsement.')
@section('canonical', $articles->currentPage() > 1 ? $articles->url($articles->currentPage()) : route('movements'))
@php
    $claims = ['independence' => 'Independence', 'autonomy' => 'Autonomy', 'self-determination' => 'Independence or autonomy',
        'irredentism' => 'Union with another state', 'sovereignty dispute' => 'Sovereignty dispute', 'unclear' => 'Not stated'];
    $african = array_diff_key($groups, array_flip(array_merge($outside, ['western-sahara'])));
    $sections = [
        'Africa' => $african,
        'Territorial dispute' => array_intersect_key($groups, ['western-sahara' => true]),
        'Territories of other countries in and near Africa' => array_intersect_key($groups, array_flip($outside)),
    ];
@endphp
@section('content')
<article class="mv-page">
    <header class="section-hero">
        <div class="kicker">The Naija Mirror / Sections</div>
        <h1>Autonomist Movements</h1>
        <p class="standfirst">Separatist, autonomist and self-determination movements across Africa, reported from local sources, in neutral words, with every claim checked.</p>
    </header>

    <section class="mv-rules" aria-labelledby="mv-rules-title">
        <h2 id="mv-rules-title" class="sr">How we cover these movements</h2>
        <p><strong>How we cover these movements.</strong> We report on them; we do not take sides.</p>
        <ul>
            <li>Inclusion in this section or in the list below is not endorsement, and says nothing about a movement’s legitimacy, size or support.</li>
            <li>A movement’s own statements are always attributed to it, and we publish them only when at least one independent source confirms what is reported.</li>
            <li>Where it is reported, we include the position of the government or the other side.</li>
            <li>We do not publish or link to calls to violence, recruitment or fundraising appeals.</li>
            <li>We do not use a movement’s flags, emblems, uniforms or rally material as story images.</li>
            <li>Claims and activity vary widely and change over time. The entries below are a reference list, not our findings, and need verification.</li>
        </ul>
        <p>Read our <a href="{{ route('policy') }}">editorial policy</a>, or <a href="{{ route('corrections') }}">ask for a correction</a>.</p>
    </section>

    <section aria-labelledby="mv-latest">
        <div class="section-heading"><h2 id="mv-latest">Latest reporting</h2></div>
        <div class="story-grid">
            @forelse($articles as $item)
                @include('partials.card')
            @empty
                <p>No stories in this section yet.</p>
            @endforelse
        </div>
        {{ $articles->links() }}
    </section>

    <section aria-labelledby="mv-list-title">
        <div class="section-heading"><h2 id="mv-list-title">Movements by country</h2><span>{{ $count }} entries</span></div>
        <ul class="mv-index" aria-label="Jump to a country">
            @foreach($groups as $slug => $group)<li><a href="#mv-{{ $slug }}">{{ $group['name'] }}</a></li>@endforeach
        </ul>

        @foreach($sections as $heading => $list)
            @if($list !== [])
                <h2 class="section-heading">{{ $heading }}</h2>
                @foreach($list as $slug => $group)
                    <section class="mv-country" id="mv-{{ $slug }}" aria-labelledby="mv-{{ $slug }}-name">
                        <h3><span id="mv-{{ $slug }}-name">{{ $group['name'] }}</span>
                            @if(\App\Support\Coverage::hasMovementFilter($slug))<a href="{{ route('movements.country', $slug) }}">Our reporting</a>@endif</h3>
                        <ul class="mv-list">
                            @foreach($group['movements'] as $movement)
                                <li>
                                    <strong>{{ $movement['name'] }} <span class="mv-claim">{{ $claims[$movement['claim']] ?? 'Not stated' }}</span></strong>
                                    <p>{{ $movement['description'] }}</p>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endforeach
            @endif
        @endforeach
    </section>

    <p class="mv-credit">
        Descriptions written by The Naija Mirror from the {{ $source['publisher'] }} article
        “<a href="{{ $source['url'] }}" rel="nofollow noopener">{{ $source['title'] }}</a>” (revision of {{ \Illuminate\Support\Carbon::parse($source['revision_date'])->format('j F Y') }},
        <a href="{{ $source['licence_url'] }}" rel="license noopener">{{ $source['licence'] }}</a>). That article carries a warning that parts of it may be machine-generated;
        its entries cover independence, autonomy and self-determination claims of very different size and activity, and none is verified by us.
        Organisation names are left out because the list’s links between named groups and these causes are not verified; the Sahrawi Arab Democratic Republic is named because it is the claimed state itself.
    </p>
</article>
@endsection
