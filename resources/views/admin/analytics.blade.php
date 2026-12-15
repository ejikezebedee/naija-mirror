@extends('layouts.admin')
@section('title', 'Audience analytics')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Insights / Audience</div><h1>Audience analytics</h1><p>{{ $from->format('j M Y') }} to {{ $to->format('j M Y') }} (UTC dates). Each source is reported separately with its own definition. Nothing is estimated.</p></div>
</div>
<form class="filter panel" method="get">
    <label>From<input type="date" name="from" value="{{ $from->toDateString() }}"></label>
    <label>To<input type="date" name="to" value="{{ $to->toDateString() }}"></label>
    @if($story)<input type="hidden" name="article" value="{{ $story->id }}">@endif
    <button>Apply</button>
    <span class="muted">Quick: <a href="?from={{ now()->toDateString() }}{{ $story ? '&article='.$story->id : '' }}">Today</a> · <a href="?from={{ now()->subDay()->toDateString() }}&to={{ now()->subDay()->toDateString() }}{{ $story ? '&article='.$story->id : '' }}">Yesterday</a> · <a href="?from={{ now()->subDays(6)->toDateString() }}">7 days</a> · <a href="?from={{ now()->subDays(27)->toDateString() }}">28 days</a> · <a href="?from={{ now()->subDays(89)->toDateString() }}">90 days</a></span>
</form>

@include('admin.partials.readers')

<section class="panel" aria-labelledby="internal-title">
    <div class="admin-heading"><h2 id="internal-title">2 · Server request counts (raw)</h2><a href="{{ route('admin.analytics.export', ['source' => 'internal', 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Export CSV</a></div>
    <p class="muted">Definition: server-side count of article page requests, updated live. Includes repeat visits. “Automated” is a user-agent heuristic that catches declared crawlers and tools but not bots disguised as browsers. No cookies or visitor identifiers are used.</p>
    @if($internalDaily->isEmpty())
        <p>No article requests recorded in this range.</p>
    @else
        <div class="editor-grid">
            <div class="table-scroll"><table>
                <caption>Top articles</caption>
                <thead><tr><th scope="col">Article</th><th scope="col">Requests</th><th scope="col">Automated</th><th scope="col">Other</th></tr></thead>
                <tbody>@foreach($internalTop as $row)<tr><td><a href="{{ route('admin.edit', $row->id) }}">{{ $row->title }}</a></td><td>{{ number_format($row->requests) }}</td><td>{{ number_format($row->automated) }}</td><td>{{ number_format($row->requests - $row->automated) }}</td></tr>@endforeach</tbody>
            </table></div>
            <div class="table-scroll"><table>
                <caption>By day</caption>
                <thead><tr><th scope="col">Date</th><th scope="col">Requests</th><th scope="col">Automated</th></tr></thead>
                <tbody>@foreach($internalDaily as $row)<tr><td>{{ $row->day }}</td><td>{{ number_format($row->requests) }}</td><td>{{ number_format($row->automated) }}</td></tr>@endforeach</tbody>
            </table></div>
        </div>
    @endif
</section>

<section class="panel" aria-labelledby="sc-title">
    <div class="admin-heading"><h2 id="sc-title">3 · Google Search Console</h2>@if($scTotals->row_count)<a href="{{ route('admin.analytics.export', ['source' => 'search_console', 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Export CSV</a>@endif</div>
    <p class="muted">Definition: Google Search clicks and impressions for web results, by page; finalised data only, so the latest 2–3 days are not yet available. Average position is impression-weighted.
        Source freshness: @if($searchConsole->last_synced_at) last imported {{ $searchConsole->last_synced_at->format('Y-m-d H:i') }} UTC, data through {{ $searchConsole->data_through?->format('Y-m-d') }}. @else never imported. @endif</p>
    @if(! $googleConnected && ! $scTotals->row_count)
        <p>Not connected. The owner can connect Search Console (read-only) on the Integrations page after approving the setup.</p>
    @elseif(! $scTotals->row_count)
        <p>No Search Console rows for this range.</p>
    @else
        <p class="metrics-inline"><span><strong>{{ number_format($scTotals->clicks) }}</strong> clicks</span><span><strong>{{ number_format($scTotals->impressions) }}</strong> impressions</span><span><strong>{{ $scTotals->impressions ? number_format(100 * $scTotals->clicks / $scTotals->impressions, 2) : '0.00' }}%</strong> CTR</span></p>
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Page</th><th scope="col">Clicks</th><th scope="col">Impressions</th><th scope="col">CTR</th><th scope="col">Avg. position</th></tr></thead>
            <tbody>@foreach($scTop as $row)<tr><td>{{ $row->page }}</td><td>{{ number_format($row->clicks) }}</td><td>{{ number_format($row->impressions) }}</td><td>{{ $row->impressions ? number_format(100 * $row->clicks / $row->impressions, 2) : '0.00' }}%</td><td>{{ $row->position !== null ? number_format($row->position, 1) : '—' }}</td></tr>@endforeach</tbody>
        </table></div>
    @endif
</section>

<section class="panel" aria-labelledby="scq-title">
    <div class="admin-heading"><h2 id="scq-title">3b · Search queries, devices and countries</h2>@if($scQueries->isNotEmpty())<a href="{{ route('admin.analytics.export', ['source' => 'search_console_queries', 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Export CSV</a>@endif</div>
    <p class="muted">Definition: the same Google Search data by search words, device and country. Google leaves out rare searches to protect searchers' privacy, so these add up to less than the page totals above.
        Source freshness: @if($scQueryFeed->last_synced_at) last imported {{ $scQueryFeed->last_synced_at->format('Y-m-d H:i') }} UTC, data through {{ $scQueryFeed->data_through?->format('Y-m-d') }}. @else never imported. @endif</p>
    @if($scQueries->isEmpty())
        <p>{{ $googleConnected ? 'No query rows for this range.' : 'Not connected.' }}</p>
    @else
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Search words</th><th scope="col">Clicks</th><th scope="col">Impressions</th><th scope="col">CTR</th><th scope="col">Avg. position</th></tr></thead>
            <tbody>@foreach($scQueries as $row)<tr><td>{{ $row->query }}</td><td>{{ number_format($row->clicks) }}</td><td>{{ number_format($row->impressions) }}</td><td>{{ $row->impressions ? number_format(100 * $row->clicks / $row->impressions, 2) : '0.00' }}%</td><td>{{ $row->position !== null ? number_format($row->position, 1) : '—' }}</td></tr>@endforeach</tbody>
        </table></div>
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Device</th><th scope="col">Clicks</th><th scope="col">Impressions</th></tr></thead>
            <tbody>@foreach($scDevices as $row)<tr><td>{{ ucfirst($row->device) }}</td><td>{{ number_format($row->clicks) }}</td><td>{{ number_format($row->impressions) }}</td></tr>@endforeach</tbody>
        </table></div>
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Country (ISO code)</th><th scope="col">Clicks</th><th scope="col">Impressions</th></tr></thead>
            <tbody>@foreach($scCountries as $row)<tr><td>{{ strtoupper($row->country) }}</td><td>{{ number_format($row->clicks) }}</td><td>{{ number_format($row->impressions) }}</td></tr>@endforeach</tbody>
        </table></div>
    @endif
    <h3>Sitemaps as Google reads them</h3>
    @if($scSitemaps->isEmpty())
        <p class="muted">No sitemap status imported yet.</p>
    @else
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Sitemap</th><th scope="col">Submitted</th><th scope="col">Last read by Google (UTC)</th><th scope="col">Addresses</th><th scope="col">Warnings</th><th scope="col">Errors</th></tr></thead>
            <tbody>@foreach($scSitemaps as $map)<tr><td>{{ $map->path }}{{ $map->is_pending ? ' (pending)' : '' }}</td><td>{{ $map->last_submitted ?? '—' }}</td><td>{{ $map->last_downloaded ?? '—' }}</td><td>{{ number_format($map->submitted) }}</td><td>{{ $map->warnings }}</td><td>{{ $map->errors }}</td></tr>@endforeach</tbody>
        </table></div>
    @endif
</section>

<section class="panel" aria-labelledby="speed-title">
    <h2 id="speed-title">Page speed (Core Web Vitals)</h2>
    <p class="muted">From Google PageSpeed Insights, newest reading per page. <strong>Field</strong> numbers are what real Chrome users experienced over the last 28 days (75th percentile; "site" means the page had too little traffic and the whole site's figure is shown). <strong>Lab</strong> numbers come from one simulated load and vary between runs. Google's targets: LCP up to 2,500 ms, INP up to 200 ms, CLS up to 0.1.</p>
    @if($speed->isEmpty())
        <p>No readings yet. The owner can save a PageSpeed API key on the Integrations page; readings then run weekly.</p>
    @else
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Page</th><th scope="col">Device</th><th scope="col">Field data for</th><th scope="col">Field LCP</th><th scope="col">Field INP</th><th scope="col">Field CLS</th><th scope="col">Lab score</th><th scope="col">Lab LCP</th><th scope="col">Measured (UTC)</th></tr></thead>
            <tbody>@foreach($speed as $row)<tr><td>{{ $row->url }}</td><td>{{ $row->strategy }}</td><td>{{ ['page' => 'this page', 'origin' => 'site', 'none' => 'no field data'][$row->field_scope] ?? $row->field_scope }}</td><td>{{ $row->field_lcp_ms !== null ? number_format($row->field_lcp_ms).' ms' : '—' }}</td><td>{{ $row->field_inp_ms !== null ? number_format($row->field_inp_ms).' ms' : '—' }}</td><td>{{ $row->field_cls ?? '—' }}</td><td>{{ $row->lab_score ?? '—' }}</td><td>{{ $row->lab_lcp_ms !== null ? number_format($row->lab_lcp_ms).' ms' : '—' }}</td><td>{{ $row->fetched_at }}</td></tr>@endforeach</tbody>
        </table></div>
    @endif
</section>

<section class="panel" aria-labelledby="ga-title">
    <div class="admin-heading"><h2 id="ga-title">4 · Google Analytics 4</h2>@if($gaTotals->row_count)<a href="{{ route('admin.analytics.export', ['source' => 'ga4', 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Export CSV</a>@endif</div>
    <p class="muted">Definition: GA4 views, sessions and engaged sessions by page path, as reported by the GA4 Data API. GA4 only measures visitors who accepted analytics cookies, so it undercounts relative to first-party requests.
        Source freshness: @if($ga4->last_synced_at) last imported {{ $ga4->last_synced_at->format('Y-m-d H:i') }} UTC, data through {{ $ga4->data_through?->format('Y-m-d') }}. @else never imported. @endif</p>
    @if(! $gaTotals->row_count)
        <p>{{ $googleConnected ? 'No GA4 rows for this range.' : 'Not connected.' }}</p>
    @else
        <p class="metrics-inline"><span><strong>{{ number_format($gaTotals->views) }}</strong> views</span><span><strong>{{ number_format($gaTotals->sessions) }}</strong> sessions</span><span><strong>{{ number_format($gaTotals->engaged) }}</strong> engaged sessions</span></p>
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Page path</th><th scope="col">Views</th><th scope="col">Sessions</th></tr></thead>
            <tbody>@foreach($gaTop as $row)<tr><td>{{ $row->page_path }}</td><td>{{ number_format($row->views) }}</td><td>{{ number_format($row->sessions) }}</td></tr>@endforeach</tbody>
        </table></div>
    @endif
</section>
@endsection
