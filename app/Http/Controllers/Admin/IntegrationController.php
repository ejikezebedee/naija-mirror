<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\SyncGoogleData;
use App\Models\Integration;
use App\Services\AuditLogger;
use App\Services\Google\GoogleClient;
use App\Services\Google\PageSpeedClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Owner-only management of read-only Google reporting connections. Nothing is connected
 * until the owner configures OAuth credentials and completes Google's consent screen.
 */
class IntegrationController
{
    public function __construct(private readonly GoogleClient $client, private readonly AuditLogger $audit) {}

    public function index(): View
    {
        Gate::authorize('integrations.manage');

        return view('admin.integrations', [
            'configured' => $this->client->isConfigured(),
            'google' => Integration::for('google'),
            'searchConsole' => Integration::for('search_console'),
            'ga4' => Integration::for('ga4'),
            'scQueries' => Integration::for('search_console_queries'),
            'scSitemaps' => Integration::for('search_console_sitemaps'),
            'pagespeed' => PageSpeedClient::integration(),
            'scProperty' => config('services.google.search_console_property'),
            'ga4Property' => config('services.google.ga4_property_id'),
            'runs' => DB::table('integration_runs')->latest('id')->limit(15)->get(),
            'redirectUri' => config('services.google.redirect'),
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        Gate::authorize('integrations.manage');
        abort_unless($this->client->isConfigured(), 409, 'Google OAuth credentials are not configured.');

        $state = Str::random(40);
        $verifier = Str::random(96);
        $request->session()->put('google_oauth', ['state' => $state, 'verifier' => $verifier, 'at' => now()->timestamp]);

        return redirect()->away($this->client->authorizationUrl($state, $verifier));
    }

    public function callback(Request $request): RedirectResponse
    {
        Gate::authorize('integrations.manage');
        $pending = $request->session()->pull('google_oauth');

        if (! is_array($pending) || ! hash_equals((string) $pending['state'], (string) $request->query('state')) || now()->timestamp - $pending['at'] > 600) {
            return redirect()->route('admin.integrations')->withErrors(['google' => 'The Google connection attempt expired or did not match. Please try again.']);
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('admin.integrations')->withErrors(['google' => 'Google access was not granted.']);
        }

        try {
            $tokens = $this->client->exchangeCode((string) $request->query('code'), $pending['verifier']);
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('admin.integrations')->withErrors(['google' => 'Google connection failed: '.$e->getMessage()]);
        }

        Integration::for('google')->fill([
            'status' => 'connected',
            'credentials' => ['refresh_token' => $tokens['refresh_token'], 'scope' => $tokens['scope']],
            'connected_by' => $request->user()->id,
            'connected_at' => now(),
            'last_error' => null,
        ])->save();
        $this->audit->record('integration.connected', 'Google', ['scope' => $tokens['scope']]);

        return redirect()->route('admin.integrations')->with('message', 'Google connected with read-only access. Run a sync to import data.');
    }

    public function sync(string $provider): RedirectResponse
    {
        Gate::authorize('integrations.manage');
        abort_unless(Integration::for('google')->isConnected(), 409, 'Google is not connected.');

        // Search Console data is final after ~2-3 days; GA4 has processing delay too.
        $end = now()->subDays(['search_console' => 3, 'search_console_queries' => 3, 'search_console_sitemaps' => 0][$provider] ?? 1)->toDateString();
        $existing = Integration::for($provider)->data_through;
        $start = $existing ? $existing->copy()->subDays(3)->toDateString() : now()->subDays(config('services.google.backfill_days'))->toDateString();

        SyncGoogleData::dispatch($provider, $start, $end);
        $this->audit->record('integration.sync_requested', $provider, ['start' => $start, 'end' => $end]);

        return back()->with('message', 'Sync queued for '.$start.' to '.$end.'.');
    }

    public function disconnect(): RedirectResponse
    {
        Gate::authorize('integrations.manage');
        $google = Integration::for('google');
        $token = $google->credentials['refresh_token'] ?? null;
        if ($token) {
            try {
                $this->client->revoke($token);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $google->fill(['status' => 'disconnected', 'credentials' => null])->save();
        $this->audit->record('integration.disconnected', 'Google');

        return back()->with('message', 'Google disconnected and the token revoked. Imported historical data is kept.');
    }

    /** Save the owner's PageSpeed Insights API key (encrypted; never shown again or written to the audit log). */
    public function savePageSpeedKey(Request $request): RedirectResponse
    {
        Gate::authorize('integrations.manage');
        // Not $request->validate(): a refused key must not be flashed back into the session as old input.
        $validator = Validator::make($request->only('api_key'), ['api_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_\-]{20,100}$/']]);
        if ($validator->fails()) {
            return back()->withErrors($validator);
        }
        $key = (string) $validator->validated()['api_key'];
        PageSpeedClient::integration()->fill([
            'status' => 'connected', 'credentials' => ['api_key' => $key], 'connected_by' => $request->user()->id,
            'connected_at' => now(), 'last_error' => null,
        ])->save();
        $this->audit->record('integration.connected', 'PageSpeed Insights', ['key' => 'saved (not recorded)']);

        return back()->with('message', 'PageSpeed API key saved (encrypted). The weekly reading runs on Mondays; run "php artisan seo:pagespeed" for one now.');
    }

    public function removePageSpeedKey(): RedirectResponse
    {
        Gate::authorize('integrations.manage');
        PageSpeedClient::integration()->fill(['status' => 'disconnected', 'credentials' => null])->save();
        $this->audit->record('integration.disconnected', 'PageSpeed Insights');

        return back()->with('message', 'PageSpeed API key removed. Earlier readings are kept.');
    }
}
