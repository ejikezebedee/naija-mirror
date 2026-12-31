@extends('layouts.admin')
@section('title', 'Automated newsroom')
@push('head')
<script src="{{ asset('assets/newsroom-monitor.js') }}?v=1" defer></script>
@endpush
@section('content')
<div class="admin-heading"><div><div class="kicker">Newsroom / Automated newsroom</div><h1>Automated newsroom</h1><p>Stories prepared on the newsroom PC arrive here through the newsroom API. The website checks every story itself (sources, dates, corroboration, evidence, copyright, independent verification, headline and summary) and publishes only what passes, within the limits below. Readers see no AI notice (owner decision of 2026-12-13); every story can be unpublished here at any time.</p></div></div>

<section class="panel" id="status">
    <h2>Status</h2>
    <dl class="snapshot">
        <dt>Switch</dt><dd>{{ $enabled ? 'On' : 'Off' }}</dd>
        <dt>Publishing now?</dt><dd>{{ $each(fn ($d) => $d->publishBlock()['message'] ?? 'Ready') }}</dd>
        <dt>Paused</dt><dd>{{ $each(fn ($d) => $d->pausedReason() ?? 'No') }}</dd>
        <dt>Refusals in a row</dt><dd>{{ $each(fn ($d) => (string) $d->refusals()) }} (highest of submission, verification and publication; {{ count($desks) > 1 ? 'an engine' : 'the newsroom' }} pauses itself at {{ config('newsroom_api.refusals_to_pause') }} submission or publication refusals in a row, or {{ config('newsroom_api.refusals_to_pause_verification', 25) }} failed verifications in a row)</dd>
        <dt>Stories today</dt><dd>{{ $each(fn ($d) => $d->publishedToday().' of '.$dailyLimit) }}</dd>
        <dt>Byline account</dt><dd>@if($system){{ $system->name }} (user #{{ $system->id }}, cannot sign in)@else Not created yet: run <code>php artisan newsroom:account</code>@endif</dd>
        <dt>Movements desk</dt><dd>{{ $movementsDesk ? 'On: stories about separatist and autonomist movements, including their own statements (attributed, never linked), may be filed.' : 'Off: the server refuses every story about a separatist or autonomist movement, in every section.' }}</dd>
        <dt>Movement stories today</dt><dd>{{ $movementsToday }}@if($movementDailyLimit > 0) of {{ $movementDailyLimit }}@else (no separate limit)@endif · {{ $movementReview ? 'each waits for a person to approve it' : 'published automatically when every check passes' }}</dd>
        <dt>Approval mode</dt><dd>{{ $independentApproval ? 'Independent approval is on: stories go to editors for review instead of being published.' : 'Single-editor mode: stories that pass every check are published automatically.' }}</dd>
    </dl>
    @foreach($desks as $d)
        @if($d->pausedReason() !== null || $d->refusals() > 0)
            <form method="post" action="{{ route('admin.newsroom-desk.resume') }}">@csrf @if(count($desks) > 1)<input type="hidden" name="engine" value="{{ $loop->first ? 'news' : 'football' }}">@endif<button class="primary">Resume the {{ $d->name() }}</button></form>
        @endif
    @endforeach
</section>

<section class="panel" aria-labelledby="monitor-title" id="quality-monitor">
    <h2 id="monitor-title">Publishing and editorial quality</h2>
    <p class="muted" id="monitor-status" role="status">Loading the latest checks…</p>
    <div id="monitor-content"></div>
    <a id="monitor-refresh" href="{{ route('admin.newsroom-desk.index', ['monitor' => 1]) }}">Refresh checks</a>
</section>

<form method="post" action="{{ route('admin.newsroom-desk.settings') }}">
    @csrf @method('PUT')
    <fieldset class="panel" id="settings">
        <legend>Settings</legend>
        @if(count($desks) > 1)<p class="muted">The switch stops both engines. The numbers below are for each of them: neither takes a place from the other.</p>@endif
        <input type="hidden" name="enabled" value="0">
        <label class="check"><input type="checkbox" name="enabled" value="1" @checked(old('enabled') !== null ? (bool) old('enabled') : $enabled)> Switch the automated newsroom on</label>
        @if($dailyLimit > 200)
            <label>Stories per day (at most)<input type="number" name="daily_limit" min="1" max="200" aria-describedby="daily-limit-hint" value="{{ old('daily_limit') }}"></label>
            <p id="daily-limit-hint">Leave blank to keep {{ number_format($dailyLimit) }} per engine. You can set a new limit from 1 to 200 here. Restoring a higher limit requires a server change.</p>
        @else
            <label>Stories per day (at most)<input type="number" name="daily_limit" min="1" max="200" required value="{{ old('daily_limit', $dailyLimit) }}"></label>
        @endif
        <label>Seconds between stories (at least)<input type="number" name="gap_seconds" min="0" max="86400" required value="{{ old('gap_seconds', $gapSeconds) }}"></label>
        <input type="hidden" name="movements_desk" value="0">
        <label class="check"><input type="checkbox" name="movements_desk" value="1" @checked(old('movements_desk') !== null ? (bool) old('movements_desk') : $movementsDesk)> Switch the movements desk on (news and statements of separatist and autonomist movements; read docs/newsroom/COVERAGE-DECISIONS.md first)</label>
        <label>Movement stories per day (at most, inside the daily limit; 0 = no separate limit)<input type="number" name="movement_daily_limit" min="0" max="200" required value="{{ old('movement_daily_limit', $movementDailyLimit) }}"></label>
        <button class="primary">Save settings</button>
    </fieldset>
</form>

<section class="panel table-scroll" id="stories">
    <h2>AI stories (last 14 days)</h2>
    <table>
        <thead><tr><th scope="col">Story</th><th scope="col">Status</th><th scope="col">Created (UTC)</th><th scope="col"></th></tr></thead>
        <tbody>
        @forelse($stories as $story)
            <tr>
                <td><a href="{{ route('admin.edit', $story) }}">{{ $story->title }}</a></td>
                <td>{{ $story->status->label() }}</td>
                <td>{{ $story->created_at?->format('Y-m-d H:i') }}</td>
                <td>@if($story->status !== \App\Enums\ArticleStatus::Archived)<form method="post" action="{{ route('admin.newsroom-desk.unpublish', $story) }}">@csrf<button>Unpublish</button></form>@endif</td>
            </tr>
        @empty
            <tr><td colspan="4">No AI stories in the last 14 days.</td></tr>
        @endforelse
        </tbody>
    </table>
</section>

<section class="panel table-scroll" id="packages">
    <h2>Latest packages (last 50)</h2>
    <table>
        <thead><tr><th scope="col">#</th><th scope="col">When (UTC)</th><th scope="col">Headline</th><th scope="col">Status</th><th scope="col">Checks</th></tr></thead>
        <tbody>
        @forelse($packages as $package)
            <tr>
                <td>{{ $package->id }}</td>
                <td>{{ $package->created_at?->format('Y-m-d H:i') }}</td>
                <td>{{ \Illuminate\Support\Str::limit($package->headline(), 90) }}<br><span class="muted">@if(count($desks) > 1)from: {{ ucfirst($desks[0]->for(\App\Services\NewsEngine\NewsEngine::behind((string) $package->token?->name))->name()) }}<br>@endif token: {{ $package->token?->name }}</span></td>
                <td>{{ $package->status }}@if($package->reason)<br><span class="muted">{{ \Illuminate\Support\Str::limit($package->reason, 200) }}</span>@endif</td>
                <td>
                    @if(isset($package->gate_report['publication']['quality']) || isset($package->gate_report['submission']['quality']))
                        @php($quality = \App\Services\Newsroom\EditorialQuality::forPackage($package))
                        <strong>{{ isset($quality['score']) ? $quality['score'].'/100' : 'Score unavailable' }}</strong>
                        @foreach($quality['findings'] as $finding)
                            <p>{{ $finding['message'] }}</p>
                        @endforeach
                    @endif
                    <details><summary>Gate report</summary>
                        @foreach((array) $package->gate_report as $stage => $report)
                            <p><strong>{{ $stage }}</strong>: {{ ($report['passed'] ?? $report['pass'] ?? false) ? 'passed' : 'failed' }}</p>
                            <ul>
                            @foreach((array) ($report['gates'] ?? []) as $gate => $result)
                                <li>{{ $gate }}: {{ $result['pass'] ? 'pass' : 'fail' }}@foreach($result['reasons'] as $why)<br><span class="muted">{{ $why }}</span>@endforeach</li>
                            @endforeach
                            @foreach((array) ($report['reasons'] ?? []) as $why)<li class="muted">{{ $why }}</li>@endforeach
                            </ul>
                        @endforeach
                    </details>
                </td>
            </tr>
        @empty
            <tr><td colspan="5">No packages yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</section>

<section class="panel table-scroll" id="tokens">
    <h2>API tokens</h2>
    <p class="muted">Tokens are created and revoked on the server with <code>php artisan newsroom:token create &lt;name&gt; --role=research|verify|publish</code>. Each story needs three different tokens: one submits it (research), one checks it (verify) and one publishes it (publish). A token that mixes these duties cannot be used. Their secrets are never stored or shown here.</p>
    <table>
        <thead><tr><th scope="col">Name</th><th scope="col">Role</th><th scope="col">Scopes</th><th scope="col">Expires</th><th scope="col">Last used (UTC)</th><th scope="col">State</th></tr></thead>
        <tbody>
        @forelse($tokens as $token)
            <tr>
                <td>{{ $token->name }}</td>
                <td>{{ $token->role() }}</td>
                <td>{{ implode(', ', $token->scopes ?? []) }}</td>
                <td>{{ $token->expires_at?->format('Y-m-d') ?? 'never' }}</td>
                <td>{{ $token->last_used_at?->format('Y-m-d H:i') ?? 'never' }}</td>
                <td>{{ $token->refusal() ?? 'active' }}</td>
            </tr>
        @empty
            <tr><td colspan="6">No tokens yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</section>
@endsection
