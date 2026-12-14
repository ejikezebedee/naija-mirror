@extends('layouts.admin')
@section('title', 'Integrations')
@section('content')
<div class="admin-heading"><div><div class="kicker">Administration / Integrations</div><h1>Integrations</h1><p>Read-only reporting connections. Owner only. Connecting sends no visitor data to Google; it only allows this site to read reports.</p></div></div>
<section class="panel">
    <h2>Google Search Console and GA4 (read-only)</h2>
    <dl class="snapshot">
        <dt>OAuth client</dt><dd>{{ $configured ? 'Configured' : 'Not configured — set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET' }}</dd>
        <dt>Redirect URI to register</dt><dd><code>{{ $redirectUri }}</code></dd>
        <dt>Search Console property</dt><dd>{{ $scProperty ?: 'Not set (GOOGLE_SEARCH_CONSOLE_PROPERTY, e.g. sc-domain:example.com)' }}</dd>
        <dt>GA4 property id</dt><dd>{{ $ga4Property ?: 'Not set (GOOGLE_GA4_PROPERTY_ID, numeric)' }}</dd>
        <dt>Connection</dt><dd>@if($google->isConnected()) Connected {{ $google->connected_at?->format('Y-m-d H:i') }} UTC · scopes: {{ $google->credentials['scope'] ?? '' }} @else Not connected @endif</dd>
    </dl>
    @if($google->isConnected())
        <div class="button-row">
            <form method="post" action="{{ route('admin.integrations.sync', 'search_console') }}">@csrf<button>Sync Search Console</button></form>
            <form method="post" action="{{ route('admin.integrations.sync', 'search_console_queries') }}">@csrf<button>Sync search queries</button></form>
            <form method="post" action="{{ route('admin.integrations.sync', 'search_console_sitemaps') }}">@csrf<button>Sync sitemap status</button></form>
            <form method="post" action="{{ route('admin.integrations.sync', 'ga4') }}">@csrf<button>Sync GA4</button></form>
            <form method="post" action="{{ route('admin.integrations.disconnect') }}">@csrf<button>Disconnect and revoke</button></form>
        </div>
        @foreach(['Search Console pages' => $searchConsole, 'Search queries' => $scQueries, 'Sitemap status' => $scSitemaps, 'GA4' => $ga4] as $label => $provider)
            <p class="muted">{{ $label }}: last import {{ $provider->last_synced_at?->format('Y-m-d H:i') ?? 'never' }}; data through {{ $provider->data_through?->format('Y-m-d') ?? '—' }}@if($provider->last_error); last error: {{ \Illuminate\Support\Str::limit($provider->last_error, 200) }}@endif</p>
        @endforeach
    @elseif($configured)
        <p><a class="primary" href="{{ route('admin.integrations.connect') }}">Connect Google (opens Google’s consent screen)</a></p>
    @endif
    <p class="muted">Activation requires the owner’s approval of the Google Cloud project, the privacy notice update and the data-retention policy. See docs/DEPLOYMENT.md § Integrations.</p>
</section>
<section class="panel">
    <h2>Google PageSpeed Insights</h2>
    <p>Measures how fast this site's own pages load, with real-visitor (field) and simulated (lab) numbers. Off until an API key is saved. Only this site's pages are ever sent to Google; no visitor data is.</p>
    <dl class="snapshot">
        <dt>API key</dt><dd>@if(filled($pagespeed->credentials['api_key'] ?? null)) Saved (encrypted) {{ $pagespeed->connected_at?->format('Y-m-d H:i') }} UTC. It is never shown again. @else Not saved @endif</dd>
        <dt>Last reading</dt><dd>{{ $pagespeed->last_synced_at?->format('Y-m-d H:i') ?? 'never' }}@if($pagespeed->last_synced_at) UTC @endif @if($pagespeed->last_error)<span class="error">Last error: {{ \Illuminate\Support\Str::limit($pagespeed->last_error, 200) }}</span>@endif</dd>
    </dl>
    <form method="post" action="{{ route('admin.integrations.pagespeed.save') }}" class="inline-form">@csrf
        <label>New API key<input name="api_key" type="password" autocomplete="off" spellcheck="false" maxlength="100" required></label>
        <button>Save key</button>
    </form>
    @error('api_key')<p class="error">{{ $message }}</p>@enderror
    @if(filled($pagespeed->credentials['api_key'] ?? null))
        <form method="post" action="{{ route('admin.integrations.pagespeed.remove') }}">@csrf<button>Remove key</button></form>
    @endif
    <p class="muted">Create the key in Google Cloud (APIs &amp; Services, enable "PageSpeed Insights API", then Credentials, API key, restricted to that API). The free quota is enough: the site makes a few requests a week. See docs/seo/GOOGLE-INTEGRATION.md.</p>
</section>
<section class="panel table-scroll">
    <h2>Recent sync runs</h2>
    <table>
        <thead><tr><th scope="col">Started (UTC)</th><th scope="col">Source</th><th scope="col">Range</th><th scope="col">Status</th><th scope="col">Rows</th><th scope="col">Message</th></tr></thead>
        <tbody>
        @forelse($runs as $run)
            <tr><td>{{ $run->started_at }}</td><td>{{ $run->provider }}</td><td>{{ $run->range_start }} → {{ $run->range_end }}</td><td>{{ $run->status }}</td><td>{{ number_format($run->rows) }}</td><td>{{ \Illuminate\Support\Str::limit((string) $run->message, 160) }}</td></tr>
        @empty
            <tr><td colspan="6">No runs yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</section>
@endsection
