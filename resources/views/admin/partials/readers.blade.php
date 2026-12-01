{{-- First-party reader analytics (App\Services\Analytics\Report). Charts are inline SVG: no scripts, no styles in attributes. --}}
@php
    $totals = $report->totals();
    $before = $report->previousTotals();
    $daily = $report->daily();
    $peak = max(1, max(array_column($daily, 'views') ?: [0]));
    $q = fn (array $extra = []) => array_filter(['from' => $from->toDateString(), 'to' => $to->toDateString()] + $extra);
    $readRate = fn ($views, $done) => $views > 0 ? (int) round(100 * $done / $views).'%' : '—';
    $bar = function (int $value, int $max) {
        $w = $max > 0 ? max(1, (int) round(80 * $value / $max)) : 0;
        return '<svg class="hbar" width="80" height="8" viewBox="0 0 80 8" aria-hidden="true"><rect width="'.$w.'" height="8" rx="1"/></svg>';
    };
    $trend = function (?array $c) {
        return $c ? '<span class="'.($c['up'] ? 'trend-up' : 'trend-down').'">'.e($c['text']).'</span>' : '';
    };
@endphp

<section class="panel readers" aria-labelledby="readers-title">
    <div class="admin-heading">
        <div>
            <h2 id="readers-title">1 · Readers{{ $story ? ': '.$story->title : '' }}</h2>
            @if($story)<p class="muted"><a href="{{ route('admin.analytics', $q()) }}">← Back to the whole site</a> · <a href="{{ $story->url() }}" target="_blank" rel="noopener">Open the story</a> · <a href="{{ route('admin.edit', $story) }}">Edit</a></p>@endif
        </div>
        <a href="{{ route('admin.analytics.export', $q(['source' => 'readers'])) }}">Export CSV</a>
    </div>

    @unless($story)
    <div class="live-box" aria-live="polite">
        <p><span class="live-dot" aria-hidden="true"></span><strong>{{ number_format($live['now']) }}</strong> {{ $live['now'] === 1 ? 'reader' : 'readers' }} on the site now <span class="muted">(last 5 minutes · <a href="{{ request()->fullUrl() }}">refresh</a>)</span></p>
        @if($live['pages']->isNotEmpty())
            <p class="muted">Being read in the last 30 minutes:
                @foreach($live['pages'] as $p)<span class="pill">{{ $p->title ?? $p->path }} · {{ $p->readers }}</span> @endforeach
            </p>
        @endif
    </div>
    @endunless

    <div class="metrics">
        <div class="metric"><span class="kicker">Visitors</span><strong>{{ number_format($totals['visitors']) }}</strong><small>{!! $trend(\App\Services\Analytics\Report::change($totals['visitors'], $before['visitors'])) !!} vs previous {{ $from->diffInDays($to) + 1 }} days</small></div>
        <div class="metric"><span class="kicker">Page views</span><strong>{{ number_format($totals['views']) }}</strong><small>{!! $trend(\App\Services\Analytics\Report::change($totals['views'], $before['views'])) !!} vs previous period</small></div>
        <div class="metric"><span class="kicker">Pages per visitor</span><strong>{{ $totals['visitors'] ? number_format($totals['views'] / $totals['visitors'], 1) : '—' }}</strong><small>how deep readers go</small></div>
        <div class="metric"><span class="kicker">Read to the end</span><strong>{{ number_format($totals['completions']) }}</strong><small>stories finished{{ $story ? ' · '.$readRate($totals['views'], $totals['completions']).' of views' : '' }}</small></div>
        @unless($story)<div class="metric"><span class="kicker">Robots filtered out</span><strong>{{ number_format($totals['bots']) }}</strong><small>declared crawlers, not counted above</small></div>@endunless
    </div>

    <figure class="day-chart">
        <figcaption class="muted">Page views per day (dark) and visitors (light), {{ $from->format('j M') }} – {{ $to->format('j M Y') }}. @if(array_sum(array_column($daily, 'views')) > 0)Busiest day: {{ number_format($peak) }} {{ $peak === 1 ? 'view' : 'views' }}.@else No views in this range yet.@endif</figcaption>
        @php($n = count($daily))
        @php($slot = 700 / max(1, $n))
        <svg viewBox="0 0 700 160" role="img" aria-label="Page views and visitors per day" preserveAspectRatio="none">
            <line x1="0" y1="150" x2="700" y2="150" class="axis"/>
            @foreach($daily as $i => $d)
                @php($hv = (int) round(140 * $d['views'] / $peak))
                @php($hu = (int) round(140 * $d['visitors'] / $peak))
                <rect class="bar-views" x="{{ round($i * $slot + $slot * 0.12, 1) }}" y="{{ 150 - $hv }}" width="{{ round($slot * 0.76, 1) }}" height="{{ $hv }}"><title>{{ $d['day'] }}: {{ number_format($d['views']) }} views, {{ number_format($d['visitors']) }} visitors</title></rect>
                <rect class="bar-visitors" x="{{ round($i * $slot + $slot * 0.3, 1) }}" y="{{ 150 - $hu }}" width="{{ round($slot * 0.4, 1) }}" height="{{ $hu }}"><title>{{ $d['day'] }}: {{ number_format($d['visitors']) }} visitors</title></rect>
            @endforeach
        </svg>
        <details><summary class="muted">Show the numbers</summary>
            <div class="table-scroll"><table><thead><tr><th scope="col">Date (UTC)</th><th scope="col">Views</th><th scope="col">Visitors</th></tr></thead>
            <tbody>@foreach(array_reverse($daily) as $d)<tr><td>{{ $d['day'] }}</td><td>{{ number_format($d['views']) }}</td><td>{{ number_format($d['visitors']) }}</td></tr>@endforeach</tbody></table></div>
        </details>
    </figure>

    @unless($story)
    @php($stories = $report->stories())
    <h3>Stories doing best</h3>
    @if($stories->isEmpty())
        <p>No story views in this range yet.</p>
    @else
        @php($maxViews = (int) $stories->max('views'))
        <div class="table-scroll"><table>
            <thead><tr><th scope="col">Story</th><th scope="col">Section</th><th scope="col">Views</th><th scope="col">Readers</th><th scope="col">Read to end</th><th scope="col">Shares</th><th scope="col">Change</th></tr></thead>
            <tbody>@foreach($stories as $row)<tr>
                <td><a href="{{ route('admin.analytics', $q(['article' => $row->article_id])) }}">{{ $row->title }}</a>@if($row->kind === 'podcast') <span class="pill">Podcast</span>@endif</td>
                <td>{{ $row->category }}</td>
                <td>{!! $bar((int) $row->views, $maxViews) !!} {{ number_format($row->views) }}</td>
                <td>{{ number_format($row->visitors) }}</td>
                <td>{{ $readRate((int) $row->views, (int) $row->completions) }}</td>
                <td>{{ number_format($row->shares) }}</td>
                <td>{!! $trend(\App\Services\Analytics\Report::change((int) $row->views, $row->previous_views)) !!}</td>
            </tr>@endforeach</tbody>
        </table></div>
        <p class="muted">Click a story to see where its readers came from, their countries and devices, and how it was shared.</p>
    @endif

    <h3>Topics doing best</h3>
    <div class="analytics-grid">
        @foreach(['section' => 'Sections', 'tag' => 'Topics (tags)', 'author' => 'Writers'] as $by => $label)
            @php($groups = $report->groups($by))
            <div class="table-scroll"><table>
                <caption>{{ $label }}</caption>
                <thead><tr><th scope="col">Name</th><th scope="col">Views</th><th scope="col">Stories</th><th scope="col">Change</th></tr></thead>
                <tbody>
                @forelse($groups as $g)<tr><td>{{ $g->name }}</td><td>{{ number_format($g->views) }}</td><td>{{ $g->stories }}</td><td>{!! $trend(\App\Services\Analytics\Report::change((int) $g->views, $g->previous_views)) !!}</td></tr>
                @empty<tr><td colspan="4" class="muted">No data yet.</td></tr>@endforelse
                </tbody>
            </table></div>
        @endforeach
    </div>
    @endunless

    <h3>Where readers come from</h3>
    <div class="analytics-grid">
        @foreach(['source' => 'Sources (visits)', 'country' => 'Countries (visitors)'] as $kind => $label)
            @php($rows = $report->dimension($kind))
            @php($max = (int) $rows->max('hits'))
            <div class="table-scroll"><table>
                <caption>{{ $label }}</caption>
                <thead><tr><th scope="col">{{ $kind === 'source' ? 'Source' : 'Country' }}</th><th scope="col">{{ $kind === 'source' ? 'Visits' : 'Visitors' }}</th></tr></thead>
                <tbody>
                @forelse($rows as $r)<tr><td>{{ $kind === 'country' ? \App\Services\Analytics\GeoIp::name($r->value) : $r->value }}</td><td>{!! $bar((int) $r->hits, $max) !!} {{ number_format($r->hits) }}</td></tr>
                @empty<tr><td colspan="2" class="muted">{{ $kind === 'country' && ! $geoIpReady ? 'The country database is not installed yet (it downloads automatically overnight).' : 'No data yet.' }}</td></tr>@endforelse
                </tbody>
            </table></div>
        @endforeach
        @foreach(($story ? ['device' => 'Devices'] : ['device' => 'Devices', 'browser' => 'Browsers and apps', 'os' => 'Phone / computer systems']) as $kind => $label)
            @php($rows = $report->dimension($kind))
            @php($max = (int) $rows->max('hits'))
            <div class="table-scroll"><table>
                <caption>{{ $label }}</caption>
                <thead><tr><th scope="col">Name</th><th scope="col">Visitors</th></tr></thead>
                <tbody>
                @forelse($rows as $r)<tr><td>{{ $r->value }}</td><td>{!! $bar((int) $r->hits, $max) !!} {{ number_format($r->hits) }}</td></tr>
                @empty<tr><td colspan="2" class="muted">No data yet.</td></tr>@endforelse
                </tbody>
            </table></div>
        @endforeach
    </div>

    <h3>Clicks and actions</h3>
    <div class="analytics-grid">
        @unless($story)
            @php($areas = $report->clickAreas())
            <div class="table-scroll"><table>
                <caption>Where readers click (part of the page)</caption>
                <thead><tr><th scope="col">Area</th><th scope="col">Clicks</th></tr></thead>
                <tbody>@forelse($areas as $r)<tr><td>{{ $r->label }}</td><td>{{ number_format($r->hits) }}</td></tr>@empty<tr><td colspan="2" class="muted">No clicks yet.</td></tr>@endforelse</tbody>
            </table></div>
            @php($links = $report->clickedLinks())
            <div class="table-scroll"><table>
                <caption>Most clicked links</caption>
                <thead><tr><th scope="col">Link</th><th scope="col">Clicks</th></tr></thead>
                <tbody>@forelse($links as $r)<tr><td>{{ $r->title ?? $r->target }}</td><td>{{ number_format($r->hits) }}</td></tr>@empty<tr><td colspan="2" class="muted">No clicks yet.</td></tr>@endforelse</tbody>
            </table></div>
        @endunless
        @php($shares = $report->events('share'))
        <div class="table-scroll"><table>
            <caption>Shares</caption>
            <thead><tr><th scope="col">Where</th><th scope="col">Clicks</th></tr></thead>
            <tbody>@forelse($shares as $r)<tr><td>{{ ['whatsapp' => 'WhatsApp', 'facebook' => 'Facebook', 'x' => 'X (Twitter)', 'linkedin' => 'LinkedIn', 'telegram' => 'Telegram', 'email' => 'Email', 'copy' => 'Copy link', 'native' => 'Phone share menu'][$r->name] ?? $r->name }}</td><td>{{ number_format($r->hits) }}</td></tr>@empty<tr><td colspan="2" class="muted">No shares yet.</td></tr>@endforelse</tbody>
        </table></div>
        @php($out = $report->events('outbound', 'target'))
        <div class="table-scroll"><table>
            <caption>Links to other websites</caption>
            <thead><tr><th scope="col">Website</th><th scope="col">Clicks</th></tr></thead>
            <tbody>@forelse($out as $r)<tr><td>{{ $r->name }}</td><td>{{ number_format($r->hits) }}</td></tr>@empty<tr><td colspan="2" class="muted">None yet.</td></tr>@endforelse</tbody>
        </table></div>
        @unless($story)
            @php($plays = $report->plays())
            <div class="table-scroll"><table>
                <caption>Podcast plays</caption>
                <thead><tr><th scope="col">Episode</th><th scope="col">Listeners</th></tr></thead>
                <tbody>@forelse($plays as $r)<tr><td>{{ $r->title }}</td><td>{{ number_format($r->hits) }}</td></tr>@empty<tr><td colspan="2" class="muted">No plays yet.</td></tr>@endforelse</tbody>
            </table></div>
            @php($other = $report->otherPages())
            <div class="table-scroll"><table>
                <caption>Other pages</caption>
                <thead><tr><th scope="col">Page</th><th scope="col">Views</th></tr></thead>
                <tbody>@forelse($other as $r)<tr><td>{{ $r->path === '/' ? 'Front page' : $r->path }}</td><td>{{ number_format($r->views) }}</td></tr>@empty<tr><td colspan="2" class="muted">No data yet.</td></tr>@endforelse</tbody>
            </table></div>
            @php($signups = (int) $report->events('signup')->sum('hits'))
            <p><strong>{{ number_format($signups) }}</strong> newsletter sign-up form {{ $signups === 1 ? 'submission' : 'submissions' }} in this range.</p>
        @endunless
    </div>

    <details class="muted">
        <summary>How these numbers are counted</summary>
        <p>Counted by this website itself when a page opens in a reader's browser, so most robots are left out. Signed-in staff are not counted. Dates are UTC.</p>
        <p><strong>Visitors</strong> are counted once per day: someone who reads on three different days counts three times. <strong>Readers</strong> of a story are people who opened it that day. <strong>Read to the end</strong> means the end of the story text was on screen after at least 15 seconds. <strong>Sources</strong> count visits arriving from outside the site; links opened inside apps such as WhatsApp usually arrive without a source and show as "Direct or app". Add <em>?utm_source=whatsapp</em> to a link you post if you want those visits named.</p>
        <p>Privacy: no cookies and nothing stored on the reader's device. No IP addresses are stored: to count a person once a day the server keeps a scrambled code made with a secret that changes every day; the secret is held only in temporary memory and expires after two days, and the codes are deleted after two days. Determined fakers can still inflate counts (for example by sending made-up browser names), so treat sudden spikes with care; new made-up values beyond 300 a day are grouped as "Other". Only daily totals are kept.</p>
        <p>Country data: <a href="https://db-ip.com" rel="noopener" target="_blank">IP Geolocation by DB-IP</a> (CC BY 4.0), looked up on our own server.</p>
    </details>
</section>
