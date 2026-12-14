<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\SyncGoogleData;
use App\Models\Integration;
use App\Services\Google\PageSpeedClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * SEO programme, phase 12: Search Console by query, device and country; sitemap status; PageSpeed Insights.
 *
 * SIMULATION: Google's APIs are replaced with Http::fake. These tests prove request shape, storage, key handling and
 * the limits on what may be sent; they are not evidence of a working connection to Google.
 */
class GoogleSeoDataTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'AIzaTESTKEY_0123456789abcdefghij';

    private function connectGoogle(): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret', 'services.google.search_console_property' => 'sc-domain:example.org']);
        Integration::for('google')->fill(['status' => 'connected', 'credentials' => ['refresh_token' => 'r', 'scope' => 'x']])->save();
    }

    public function test_search_queries_are_imported_by_device_and_country(): void
    {
        $this->connectGoogle();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'at', 'expires_in' => 3599]),
            'www.googleapis.com/webmasters/*' => Http::response(['rows' => [
                ['keys' => ['2026-12-10', 'tinubu budget 2027', 'MOBILE', 'nga'], 'clicks' => 12, 'impressions' => 300, 'ctr' => 0.04, 'position' => 4.5],
                ['keys' => ['2026-12-10', 'tinubu budget 2027', 'DESKTOP', 'gbr'], 'clicks' => 1, 'impressions' => 20, 'ctr' => 0.05, 'position' => 7.0],
            ]]),
        ]);

        SyncGoogleData::dispatchSync('search_console_queries', '2026-12-08', '2026-12-10');
        SyncGoogleData::dispatchSync('search_console_queries', '2026-12-08', '2026-12-10');

        $this->assertSame(2, DB::table('search_console_queries')->count(), 're-running a range overwrites it');
        $row = DB::table('search_console_queries')->where('device', 'mobile')->first();
        $this->assertSame(['tinubu budget 2027', 'nga', 12], [$row->query, $row->country, (int) $row->clicks]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'searchAnalytics/query') && $r['dimensions'] === ['date', 'query', 'device', 'country'] && $r['dataState'] === 'final');
        $this->assertSame('2026-12-10', Integration::for('search_console_queries')->data_through->toDateString());
    }

    public function test_sitemap_status_replaces_the_previous_reading(): void
    {
        $this->connectGoogle();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'at', 'expires_in' => 3599]),
            'www.googleapis.com/webmasters/*' => Http::response(['sitemap' => [
                ['path' => 'https://example.org/sitemap.xml', 'isSitemapsIndex' => true, 'isPending' => false, 'lastSubmitted' => '2026-12-01T10:00:00.000Z',
                    'lastDownloaded' => '2026-12-13T08:30:00.000Z', 'warnings' => '0', 'errors' => '1', 'contents' => [['type' => 'web', 'submitted' => '318']]],
                ['path' => 'https://example.org/news-sitemap.xml', 'type' => 'sitemap', 'contents' => [['type' => 'news', 'submitted' => '152'], ['type' => 'image', 'submitted' => '10']]],
            ]]),
        ]);
        DB::table('search_console_sitemaps')->insert(['path' => 'https://example.org/old.xml', 'fetched_at' => now()]);

        SyncGoogleData::dispatchSync('search_console_sitemaps', '2026-12-14', '2026-12-14');

        $maps = DB::table('search_console_sitemaps')->orderBy('path')->get();
        $this->assertSame(['https://example.org/news-sitemap.xml', 'https://example.org/sitemap.xml'], $maps->pluck('path')->all());
        $this->assertSame(162, (int) $maps[0]->submitted);
        $this->assertSame([1, 1, '2026-12-13 08:30:00'], [(int) $maps[1]->is_index, (int) $maps[1]->errors, (string) $maps[1]->last_downloaded]);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/sites/sc-domain%3Aexample.org/sitemaps'));
    }

    public function test_pagespeed_stores_field_and_lab_numbers_apart_and_sends_the_key_in_a_header(): void
    {
        config(['app.url' => 'https://example.org']);
        PageSpeedClient::integration()->fill(['status' => 'connected', 'credentials' => ['api_key' => self::KEY]])->save();
        Http::fake(['www.googleapis.com/pagespeedonline/*' => Http::response([
            'loadingExperience' => ['origin_fallback' => true, 'metrics' => ['LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 9999]]],
            'originLoadingExperience' => ['overall_category' => 'FAST', 'metrics' => [
                'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 2100], 'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 150], 'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 3],
            ]],
            'lighthouseResult' => ['categories' => ['performance' => ['score' => 0.91]], 'audits' => [
                'largest-contentful-paint' => ['numericValue' => 1612.4], 'cumulative-layout-shift' => ['numericValue' => 0], 'total-blocking-time' => ['numericValue' => 40.2],
            ]],
        ])]);

        $row = app(PageSpeedClient::class)->measure('https://example.org/news/a-story');

        $this->assertSame(['origin', 2100, 150, 0.03, 'FAST', 91, 1612, 0.0, 40], [$row['field_scope'], $row['field_lcp_ms'], $row['field_inp_ms'], $row['field_cls'], $row['field_category'], $row['lab_score'], $row['lab_lcp_ms'], $row['lab_cls'], $row['lab_tbt_ms']]);
        $this->assertSame(1, DB::table('pagespeed_results')->count());
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Goog-Api-Key', self::KEY) && ! str_contains($r->url(), self::KEY) && $r['strategy'] === 'mobile');
    }

    public function test_pagespeed_only_measures_this_sites_https_pages_and_is_off_without_a_key(): void
    {
        config(['app.url' => 'https://example.org']);
        Http::fake();
        $client = app(PageSpeedClient::class);

        $this->artisan('seo:pagespeed')->expectsOutputToContain('No PageSpeed API key saved')->assertExitCode(0);
        PageSpeedClient::integration()->fill(['status' => 'connected', 'credentials' => ['api_key' => self::KEY]])->save();
        foreach (['https://evil.example/x', 'http://example.org/', 'https://example.org:8443/', 'https://user@example.org/', 'https://example.org.evil.example/', 'javascript:alert(1)', 'https://www.ipob.org/'] as $url) {
            try {
                $client->measure($url);
                $this->fail('measured '.$url);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->artisan('seo:pagespeed', ['--url' => ['https://evil.example/']])->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_a_refused_pagespeed_reading_shows_its_error_on_the_integrations_page(): void
    {
        config(['app.url' => 'https://example.org']);
        PageSpeedClient::integration()->fill(['status' => 'connected', 'credentials' => ['api_key' => self::KEY]])->save();
        Http::fake(['www.googleapis.com/pagespeedonline/*' => Http::sequence()
            ->push(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Requests from this key '.self::KEY.' are blocked.']], 403)
            ->push(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.9]]]])]);

        $this->artisan('seo:pagespeed', ['--url' => ['https://example.org/']])->assertExitCode(1);

        $row = PageSpeedClient::integration();
        $this->assertSame('error', $row->status);
        $this->assertStringContainsString('HTTP 403, PERMISSION_DENIED', (string) $row->last_error);
        // Google's own text (which can repeat the key) is never kept.
        $this->assertStringNotContainsString(self::KEY, (string) $row->last_error);
        $this->assertStringNotContainsString('blocked', (string) $row->last_error);
        $this->assertSame(0, DB::table('pagespeed_results')->count());

        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.integrations'))->assertOk()->assertSee('Last error: PageSpeed Insights API error (HTTP 403, PERMISSION_DENIED)', false)->assertDontSee(self::KEY);

        // The next good reading clears it.
        $this->artisan('seo:pagespeed', ['--url' => ['https://example.org/']])->assertExitCode(0);
        $row = PageSpeedClient::integration()->fresh();
        $this->assertSame('connected', $row->status);
        $this->assertNull($row->last_error);
        $this->assertNotNull($row->last_synced_at);
    }

    public function test_search_console_rows_older_than_the_retention_are_pruned(): void
    {
        $row = fn (string $date, string $hash) => ['date' => $date, 'row_hash' => $hash, 'query' => 'q', 'device' => 'MOBILE', 'country' => 'nga', 'clicks' => 1, 'impressions' => 2, 'ctr' => 0.5, 'position' => 3, 'fetched_at' => now()];
        $daily = fn (string $date, string $hash) => ['date' => $date, 'page_hash' => $hash, 'page' => 'https://example.org/', 'clicks' => 1, 'impressions' => 2, 'ctr' => 0.5, 'position' => 3, 'fetched_at' => now()];
        $old = now()->subMonths(17)->toDateString();
        $kept = now()->subMonths(15)->toDateString();
        DB::table('search_console_queries')->insert([$row($old, str_repeat('a', 40)), $row($kept, str_repeat('b', 40))]);
        DB::table('search_console_daily')->insert([$daily($old, str_repeat('a', 40)), $daily($kept, str_repeat('b', 40))]);

        $this->artisan('analytics:prune')->assertExitCode(0);
        $this->assertSame([$kept], DB::table('search_console_queries')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        $this->assertSame([$kept], DB::table('search_console_daily')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all());

        // 0 keeps everything.
        config(['services.google.retention_months' => 0]);
        DB::table('search_console_queries')->insert($row($old, str_repeat('c', 40)));
        $this->artisan('analytics:prune')->assertExitCode(0);
        $this->assertSame(2, DB::table('search_console_queries')->count());
    }

    public function test_the_owner_saves_the_key_encrypted_and_it_is_never_shown_or_audited(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.integrations.pagespeed.save'), ['api_key' => self::KEY])->assertRedirect();

        $stored = DB::table('integrations')->where('provider', 'pagespeed')->value('credentials');
        $this->assertStringNotContainsString(self::KEY, (string) $stored);
        $this->assertSame(self::KEY, PageSpeedClient::integration()->credentials['api_key']);
        $this->assertStringNotContainsString(self::KEY, (string) DB::table('audit_logs')->get()->toJson());
        $this->signIn($owner)->get(route('admin.integrations'))->assertOk()->assertSee('Saved (encrypted)')->assertDontSee(self::KEY);

        $this->signIn($owner)->post(route('admin.integrations.pagespeed.save'), ['api_key' => 'bad key! '.self::KEY])
            ->assertSessionHasErrors('api_key')->assertSessionMissing('_old_input');
        $this->signIn($owner)->post(route('admin.integrations.pagespeed.remove'))->assertRedirect();
        $this->assertFalse(app(PageSpeedClient::class)->isConfigured());

        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post(route('admin.integrations.pagespeed.save'), ['api_key' => self::KEY])->assertForbidden();
        $this->signIn($editor)->post(route('admin.integrations.pagespeed.remove'))->assertForbidden();
        $this->signIn($this->staff(Role::Administrator))->post(route('admin.integrations.pagespeed.save'), ['api_key' => self::KEY])->assertForbidden();
    }

    public function test_only_known_sources_can_be_synced_and_exports_are_formula_safe(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->connectGoogle();
        Queue::fake();
        $this->signIn($owner)->post('/admin/integrations/anything/sync')->assertNotFound();
        $this->signIn($owner)->post(route('admin.integrations.sync', 'search_console_queries'))->assertRedirect();
        Queue::assertPushed(SyncGoogleData::class, fn ($job) => $job->provider === 'search_console_queries');

        DB::table('search_console_queries')->insert(['date' => now()->subDays(3)->toDateString(), 'row_hash' => sha1('f'), 'query' => '=HYPERLINK("http://x")', 'device' => 'mobile', 'country' => 'nga',
            'clicks' => 1, 'impressions' => 2, 'ctr' => 0.5, 'position' => 1, 'fetched_at' => now()]);
        $csv = $this->signIn($owner)->get(route('admin.analytics.export', ['source' => 'search_console_queries']))->assertOk()->streamedContent();
        $this->assertStringContainsString("\"'=HYPERLINK(", $csv);
    }

    public function test_analytics_page_shows_queries_sitemaps_and_speed_with_their_definitions(): void
    {
        DB::table('search_console_queries')->insert(['date' => now()->subDays(3)->toDateString(), 'row_hash' => sha1('x'), 'query' => 'naija mirror election', 'device' => 'mobile', 'country' => 'nga',
            'clicks' => 5, 'impressions' => 50, 'ctr' => 0.1, 'position' => 3.2, 'fetched_at' => now()]);
        DB::table('search_console_sitemaps')->insert(['path' => 'https://example.org/sitemap.xml', 'submitted' => 318, 'fetched_at' => now()]);
        DB::table('pagespeed_results')->insert(['url' => 'https://example.org/', 'url_hash' => sha1('https://example.org/'), 'strategy' => 'mobile', 'field_scope' => 'origin',
            'field_lcp_ms' => 2100, 'lab_score' => 91, 'lab_lcp_ms' => 1612, 'fetched_at' => now()]);

        $this->signIn($this->staff(Role::Editor))->get(route('admin.analytics'))->assertOk()
            ->assertSee('naija mirror election')->assertSee('NGA')->assertSee('Mobile')
            ->assertSee('https://example.org/sitemap.xml')
            ->assertSee('2,100 ms')->assertSee('Google leaves out rare searches')->assertSee('one simulated load');

        $csv = $this->signIn($this->staff(Role::Editor))->get(route('admin.analytics.export', ['source' => 'search_console_queries']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"naija mirror election",mobile,nga,5,50', $csv);
    }

    public function test_daily_sync_queues_the_new_sources_and_the_weekly_speed_reading_waits_for_a_key(): void
    {
        $this->connectGoogle();
        Queue::fake();
        $this->artisan('analytics:sync')->assertExitCode(0);
        Queue::assertPushed(SyncGoogleData::class, fn ($job) => $job->provider === 'search_console_queries');
        Queue::assertPushed(SyncGoogleData::class, fn ($job) => $job->provider === 'search_console_sitemaps');

        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'seo:pagespeed'));
        $this->assertNotNull($event);
        $this->assertFalse($event->filtersPass($this->app));
        PageSpeedClient::integration()->fill(['status' => 'connected', 'credentials' => ['api_key' => self::KEY]])->save();
        $this->assertTrue($event->filtersPass($this->app));
    }
}
