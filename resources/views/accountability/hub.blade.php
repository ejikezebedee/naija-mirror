@extends('layouts.public')
@section('title', 'Government Accountability Centre | '.config('app.name'))
@section('description', 'Public projects, budgets and promises tracked against official records, with every source shown.')
@section('canonical', route('accountability'))
@section('robots', \App\Support\Robots::for($counts['projects'] + $counts['promises'] + $counts['budgets'] > 0 || $reports->isNotEmpty()))
@push('head')<link rel="stylesheet" href="{{ asset('assets/politics.css') }}">@endpush
@section('content')
<article class="pol-page acc-page">
    <header class="section-hero">
        <p class="kicker">The Naija Mirror</p>
        <h1>Government Accountability Centre</h1>
        <p class="standfirst">What was promised, what was budgeted, and what was delivered. Every entry is checked by our reporters against an official source before it appears here.</p>
    </header>

    <div class="acc-stats">
        <a class="acc-stat" href="{{ route('accountability.projects') }}"><strong>{{ number_format($counts['projects']) }}</strong> public projects tracked</a>
        <a class="acc-stat" href="{{ route('accountability.projects', ['status' => 'stalled']) }}"><strong>{{ number_format($counts['stalled']) }}</strong> stalled or abandoned</a>
        <a class="acc-stat" href="{{ route('accountability.promises') }}"><strong>{{ number_format($counts['promises']) }}</strong> promises tracked · {{ $counts['kept'] }} kept · {{ $counts['broken'] }} broken</a>
        <a class="acc-stat" href="{{ route('accountability.budgets') }}"><strong>{{ number_format($counts['budgets']) }}</strong> budget lines compared with spending</a>
    </div>

    <section class="pol-section" aria-labelledby="acc-trackers">
        <h2 id="acc-trackers">Trackers</h2>
        <ul class="acc-trackers">
            <li><a href="{{ route('hub', 'imo-south-east-promises') }}">Imo and the South East: promises versus delivery</a><span>Our South East accountability page</span></li>
            <li><a href="{{ route('accountability.projects') }}">Public project tracker</a><span>Announced and completed projects</span></li>
            <li><a href="{{ route('accountability.budgets') }}">Budget tracker</a><span>Approved allocations against documented spending</span></li>
            <li><a href="{{ route('accountability.promises') }}">Promise tracker</a><span>Public commitments and what became of them</span></li>
            @foreach($trackers as $tracker)
                <li><a href="{{ route('accountability.projects', ['sector' => $tracker['sector']]) }}">{{ $tracker['label'] }}</a><span>{{ $tracker['count'] }} {{ $tracker['count'] === 1 ? 'project' : 'projects' }}</span></li>
            @endforeach
            <li><a href="{{ route('politics.data') }}">Public officials directory</a><span>Verified public-office information</span></li>
            <li><a href="{{ route('accountability.evidence') }}">Evidence centre</a><span>The official documents behind every entry</span></li>
            <li><a href="{{ route('accountability.report') }}">Report a problem</a><span>Tell our reporters about a project or service near you</span></li>
        </ul>
    </section>

    @if($latestProjects->isNotEmpty())
    <section class="pol-section" aria-labelledby="acc-latest-projects">
        <h2 id="acc-latest-projects">Recently added projects</h2>
        <ul class="pol-list">@foreach($latestProjects as $p)<li><a href="{{ $p->url() }}">{{ $p->title }}</a> <span class="muted">{{ \App\Support\Accountability::STATES[$p->state] ?? $p->state }} · {{ $p->statusLabel() }}</span></li>@endforeach</ul>
    </section>
    @endif

    @if($latestPromises->isNotEmpty())
    <section class="pol-section" aria-labelledby="acc-latest-promises">
        <h2 id="acc-latest-promises">Promises we are tracking</h2>
        <ul class="pol-list">@foreach($latestPromises as $p)<li><a href="{{ $p->url() }}">{{ $p->title }}</a> <span class="muted">{{ $p->who() }} · <span class="acc-verdict acc-{{ $p->commitment_status }}">{{ $p->statusLabel() }}</span></span></li>@endforeach</ul>
    </section>
    @endif

    @if($reports->isNotEmpty())
    <section class="pol-section" aria-labelledby="acc-reports">
        <h2 id="acc-reports">Accountability reports</h2>
        <ul class="pol-list">@foreach($reports as $article)<li><a href="{{ $article->url() }}">{{ $article->title }}</a> <span class="muted">{{ $article->publish_at->setTimezone(config('site.display_timezone'))->format('j F Y') }}</span></li>@endforeach</ul>
    </section>
    @endif

    @if($counts['projects'] + $counts['promises'] + $counts['budgets'] === 0)
        <p class="notice">Our reporters are adding the first verified records. <a href="{{ route('accountability.report') }}">Tell us about a project in your area.</a></p>
    @endif
</article>
@endsection
