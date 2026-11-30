@extends('layouts.public')
@section('title', $bill->title.' | Legislation | '.config('app.name'))
@section('description', \Illuminate\Support\Str::limit(strip_tags((string) $bill->summary) ?: $bill->title.': stage '.$bill->stageLabel().', with official sources.', 155))
@section('canonical', $bill->url())
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="{{ route('politics.data') }}">Political database</a> &rsaquo; <a href="{{ route('politics.data.legislation') }}">Legislation</a> &rsaquo; <span>{{ $bill->title }}</span></nav>
    <header class="section-hero">
        <p class="kicker">{{ $bill->country->name }} &middot; Legislation</p>
        <h1>{{ $bill->title }}</h1>
    </header>

    <dl class="pol-facts">
        <div><dt>Current stage</dt><dd>{{ $bill->stageLabel() }}</dd></div>
        @if($bill->bill_number)<div><dt>Bill number</dt><dd>{{ $bill->bill_number }}</dd></div>@endif
        @if($bill->chamber)<div><dt>Chamber</dt><dd>{{ $bill->chamber }}</dd></div>@endif
        @if($bill->introduced_on)<div><dt>Introduced</dt><dd><time datetime="{{ $bill->introduced_on->toDateString() }}">{{ $bill->introduced_on->format('j F Y') }}</time></dd></div>@endif
        @if($bill->sponsor?->isLive())<div><dt>Sponsor</dt><dd><a href="{{ $bill->sponsor->url() }}">{{ $bill->sponsor->name }}</a></dd></div>@endif
    </dl>

    @include('politics.partials.summary', ['text' => $bill->summary])

    <section class="pol-section" aria-labelledby="pol-timeline">
        <h2 id="pol-timeline">Stages so far</h2>
        @forelse($bill->events as $event)
            @if($loop->first)<ol class="pol-timeline">@endif
            <li>
                <p class="pol-when"><time datetime="{{ $event->occurred_on->toDateString() }}">{{ $event->occurred_on->format('j F Y') }}</time></p>
                <h3>{{ $event->stageLabel() }}</h3>
                @if($event->description)<p class="preserve">{{ $event->description }}</p>@endif
                <p class="muted">Source: @if($event->source_url)<a href="{{ $event->source_url }}" rel="noopener noreferrer external">{{ $event->source_name }}</a>@else{{ $event->source_name }}@endif</p>
            </li>
            @if($loop->last)</ol>@endif
        @empty
            <p class="muted">No stages have been recorded yet.</p>
        @endforelse
    </section>

    @include('politics.partials.coverage', ['coverage' => $coverage])
    @include('politics.partials.provenance', ['record' => $bill])
</article>
@endsection
