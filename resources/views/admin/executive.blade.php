@extends('layouts.admin')
@section('title', 'Executive dashboard')
@section('content')
@php($R = \App\Services\Analytics\Report::class)
@php($trend = fn (?array $c) => $c ? '<span class="'.($c['up'] ? 'trend-up' : 'trend-down').'">'.e($c['text']).'</span>' : '')
@php($a = $audience['now'])
@php($b = $audience['before'])
<div class="admin-heading">
    <div><div class="kicker">Newsroom / Executive</div><h1>Executive dashboard</h1>
        <p>The last {{ $days }} days ({{ $from->format('j M') }} – {{ $to->format('j M Y') }}, UTC), compared with the {{ $days }} days before. Every figure is counted from the site's own records.</p></div>
    <nav class="filter" aria-label="Period">@foreach([7, 28, 90] as $d)<a href="{{ route('admin.executive', ['days' => $d]) }}" @if($days === $d) aria-current="page" class="pill" @endif>{{ $d }} days</a>@endforeach</nav>
</div>

<section class="panel" aria-labelledby="exec-audience">
    <div class="admin-heading"><h2 id="exec-audience">Audience</h2><a href="{{ route('admin.analytics', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Full analytics →</a></div>
    <div class="metrics">
        <div class="metric"><span class="kicker">Visitors</span><strong>{{ number_format($a['visitors']) }}</strong><small>{!! $trend($R::change($a['visitors'], $b['visitors'])) !!} vs previous</small></div>
        <div class="metric"><span class="kicker">Page views</span><strong>{{ number_format($a['views']) }}</strong><small>{!! $trend($R::change($a['views'], $b['views'])) !!} vs previous</small></div>
        <div class="metric"><span class="kicker">Read to the end</span><strong>{{ number_format($a['completions']) }}</strong><small>{!! $trend($R::change($a['completions'], $b['completions'])) !!} vs previous</small></div>
        <div class="metric"><span class="kicker">Newsletter</span><strong>{{ number_format($audienceBase['subscribers']) }}</strong><small>confirmed subscribers · +{{ $audienceBase['newSubscribers'] }} in period</small></div>
        @if($shopSales !== null)<div class="metric"><span class="kicker">Shop sales</span><strong>{{ collect($shopSales)->map(fn ($minor, $code) => \App\Support\Money::label($minor, $code))->join(' + ') ?: '0' }}</strong><small>before refunds. <a href="{{ route('admin.shop.figures', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Shop figures</a></small></div>@endif
        <div class="metric"><span class="kicker">Other revenue</span><strong>—</strong><small>not connected yet to this page (membership and advertising have their own pages)</small></div>
    </div>
    @php($peak = max(1, max(array_column($audience['daily'], 'visitors') ?: [0])))
    @php($slot = 700 / max(1, count($audience['daily'])))
    <figure class="day-chart">
        <svg viewBox="0 0 700 80" role="img" aria-label="Visitors per day" preserveAspectRatio="none">
            @foreach($audience['daily'] as $i => $d)
                @php($h = (int) round(72 * $d['visitors'] / $peak))
                <rect class="bar-views" x="{{ round($i * $slot + $slot * 0.15, 1) }}" y="{{ 76 - $h }}" width="{{ round($slot * 0.7, 1) }}" height="{{ $h }}"><title>{{ $d['day'] }}: {{ $d['visitors'] }} visitors</title></rect>
            @endforeach
        </svg>
        <figcaption class="muted">Visitors per day.</figcaption>
    </figure>
    <div class="analytics-grid">
        <div class="table-scroll"><table><caption>Top stories</caption><thead><tr><th scope="col">Story</th><th scope="col">Views</th></tr></thead>
            <tbody>@forelse($topStories as $s)<tr><td><a href="{{ route('admin.analytics', ['article' => $s->article_id, 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">{{ $s->title }}</a></td><td>{{ number_format($s->views) }}</td></tr>@empty<tr><td colspan="2" class="muted">No views yet.</td></tr>@endforelse</tbody></table></div>
        <div class="table-scroll"><table><caption>Sections read most</caption><thead><tr><th scope="col">Section</th><th scope="col">Views</th></tr></thead>
            <tbody>@forelse($topSections as $s)<tr><td>{{ $s->name }}</td><td>{{ number_format($s->views) }} {!! $trend($R::change((int) $s->views, $s->previous_views)) !!}</td></tr>@empty<tr><td colspan="2" class="muted">No views yet.</td></tr>@endforelse</tbody></table></div>
        <div class="table-scroll"><table><caption>Where readers come from</caption><thead><tr><th scope="col">Source</th><th scope="col">Visits</th></tr></thead>
            <tbody>@forelse($sources as $s)<tr><td>{{ $s->value }}</td><td>{{ number_format($s->hits) }}</td></tr>@empty<tr><td colspan="2" class="muted">No visits yet.</td></tr>@endforelse</tbody></table></div>
    </div>
</section>

<div class="editor-grid">
    <section class="panel" aria-labelledby="exec-publishing">
        <h2 id="exec-publishing">Publishing</h2>
        <p class="metrics-inline"><span><strong>{{ $publishing['now'] }}</strong> stories published {!! $trend($R::change($publishing['now'], $publishing['before'])) !!}</span><span><strong>{{ $publishing['podcasts'] }}</strong> podcast episodes</span></p>
        <div class="analytics-grid">
            <div class="table-scroll"><table><caption>By section</caption><tbody>@forelse($publishing['bySection'] as $name => $total)<tr><td>{{ $name }}</td><td>{{ $total }}</td></tr>@empty<tr><td class="muted">None in this period.</td></tr>@endforelse</tbody></table></div>
            <div class="table-scroll"><table><caption>By writer</caption><tbody>@forelse($publishing['byWriter'] as $name => $total)<tr><td>{{ $name }}</td><td>{{ $total }}</td></tr>@empty<tr><td class="muted">None in this period.</td></tr>@endforelse</tbody></table></div>
        </div>
    </section>
    <div>
        <section class="panel" aria-labelledby="exec-workload">
            <h2 id="exec-workload">Newsroom workload</h2>
            <ul class="plain-list">
                <li><a href="{{ route('admin.articles', ['status' => 'review']) }}">{{ $workload['review'] }} waiting for review</a> · {{ $workload['drafts'] }} drafts · {{ $workload['scheduled'] }} scheduled</li>
                <li><a href="{{ route('admin.assignments', ['show' => 'all']) }}">{{ $workload['openAssignments'] }} open assignments</a>@if($workload['overdueAssignments']) · <a class="trend-down" href="{{ route('admin.assignments', ['show' => 'overdue']) }}">{{ $workload['overdueAssignments'] }} overdue</a>@endif · {{ $workload['doneAssignments'] }} done in period</li>
                <li>Breaking news: {{ $workload['breaking'] ? $workload['breaking'].' on the site now' : 'none showing' }}</li>
            </ul>
        </section>
        <section class="panel" aria-labelledby="exec-accountability">
            <h2 id="exec-accountability">Accountability centre</h2>
            <ul class="plain-list">
                <li>{{ $accountability['live'] }} verified records public · <a href="{{ route('admin.politics.index') }}">{{ $accountability['awaiting'] }} awaiting verification</a></li>
                <li><a href="{{ route('admin.community-reports') }}">{{ $accountability['reportsNew'] }} new community reports</a> · {{ $accountability['reportsPeriod'] }} received in period</li>
            </ul>
        </section>
        <section class="panel" aria-labelledby="exec-readers">
            <h2 id="exec-readers">Readers waiting</h2>
            <ul class="plain-list">
                <li><a href="{{ route('admin.comments') }}">{{ $audienceBase['commentsPending'] }} comments to moderate</a></li>
                <li><a href="{{ route('admin.enquiries') }}">{{ $audienceBase['enquiriesNew'] }} new reader enquiries</a></li>
            </ul>
        </section>
    </div>
</div>
@endsection
