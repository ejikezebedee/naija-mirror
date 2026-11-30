<?php

namespace App\Jobs;

use App\Models\Integration;
use App\Services\Google\GoogleClient;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Pulls aggregate, read-only reporting data from Google into local tables:
 *  - search_console: Search Analytics (date x page) clicks, impressions, CTR, position; finalised data only.
 *  - ga4: GA4 Data API runReport (date x pagePath) views, sessions, active users, engaged sessions.
 * Re-running a range overwrites it (idempotent upserts). Every run is recorded in integration_runs.
 */
class SyncGoogleData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(public string $provider, public string $start, public string $end) {}

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('google-sync-'.$this->provider))->releaseAfter(120)->expireAfter(900)];
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(GoogleClient $client): void
    {
        $google = Integration::for('google');
        $runId = DB::table('integration_runs')->insertGetId([
            'provider' => $this->provider, 'range_start' => $this->start, 'range_end' => $this->end,
            'status' => 'running', 'rows' => 0, 'started_at' => now(),
        ]);

        try {
            if (! $google->isConnected()) {
                throw new RuntimeException('Google is not connected.');
            }
            $rows = $this->provider === 'search_console'
                ? $this->searchConsole($client, $google)
                : $this->ga4($client, $google);

            DB::table('integration_runs')->where('id', $runId)->update(['status' => 'succeeded', 'rows' => $rows, 'finished_at' => now()]);
            $provider = Integration::for($this->provider);
            $provider->fill(['status' => 'connected', 'last_synced_at' => now(), 'last_error' => null]);
            if ($provider->data_through === null || $provider->data_through->lt(CarbonImmutable::parse($this->end))) {
                $provider->data_through = CarbonImmutable::parse($this->end)->toMutable();
            }
            $provider->save();
        } catch (Throwable $e) {
            DB::table('integration_runs')->where('id', $runId)->update(['status' => 'failed', 'message' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()]);
            Integration::for($this->provider)->fill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
            throw $e;
        }
    }

    private function searchConsole(GoogleClient $client, Integration $google): int
    {
        $property = config('services.google.search_console_property');
        if (blank($property)) {
            throw new RuntimeException('GOOGLE_SEARCH_CONSOLE_PROPERTY is not set.');
        }
        $url = 'https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($property).'/searchAnalytics/query';
        $total = 0;
        $startRow = 0;
        do {
            $response = $client->api($google)->post($url, [
                'startDate' => $this->start,
                'endDate' => $this->end,
                'dimensions' => ['date', 'page'],
                'type' => 'web',
                'dataState' => 'final',
                'rowLimit' => 25000,
                'startRow' => $startRow,
            ]);
            if (! $response->successful()) {
                throw new RuntimeException('Search Console API error (HTTP '.$response->status().').');
            }
            $rows = $response->json('rows') ?? [];
            $now = now();
            $batch = array_map(fn (array $row) => [
                'date' => $row['keys'][0],
                'page_hash' => sha1($row['keys'][1]),
                'page' => $row['keys'][1],
                'clicks' => (int) $row['clicks'],
                'impressions' => (int) $row['impressions'],
                'ctr' => round((float) $row['ctr'], 6),
                'position' => round((float) $row['position'], 3),
                'fetched_at' => $now,
            ], $rows);
            foreach (array_chunk($batch, 500) as $chunk) {
                DB::table('search_console_daily')->upsert($chunk, ['date', 'page_hash'], ['page', 'clicks', 'impressions', 'ctr', 'position', 'fetched_at']);
            }
            $total += count($rows);
            $startRow += 25000;
        } while (count($rows) === 25000);

        return $total;
    }

    private function ga4(GoogleClient $client, Integration $google): int
    {
        $property = config('services.google.ga4_property_id');
        if (blank($property) || ! ctype_digit((string) $property)) {
            throw new RuntimeException('GOOGLE_GA4_PROPERTY_ID must be the numeric GA4 property id.');
        }
        $url = 'https://analyticsdata.googleapis.com/v1beta/properties/'.$property.':runReport';
        $total = 0;
        $offset = 0;
        $limit = 50000;
        do {
            $response = $client->api($google)->post($url, [
                'dateRanges' => [['startDate' => $this->start, 'endDate' => $this->end]],
                'dimensions' => [['name' => 'date'], ['name' => 'pagePath']],
                'metrics' => [['name' => 'screenPageViews'], ['name' => 'sessions'], ['name' => 'activeUsers'], ['name' => 'engagedSessions']],
                'limit' => $limit,
                'offset' => $offset,
                'keepEmptyRows' => false,
            ]);
            if (! $response->successful()) {
                throw new RuntimeException('GA4 Data API error (HTTP '.$response->status().').');
            }
            $rows = $response->json('rows') ?? [];
            $now = now();
            $batch = array_map(function (array $row) use ($now) {
                $date = $row['dimensionValues'][0]['value'];
                $path = $row['dimensionValues'][1]['value'];

                return [
                    'date' => substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2),
                    'page_hash' => sha1($path),
                    'page_path' => $path,
                    'screen_page_views' => (int) $row['metricValues'][0]['value'],
                    'sessions' => (int) $row['metricValues'][1]['value'],
                    'active_users' => (int) $row['metricValues'][2]['value'],
                    'engaged_sessions' => (int) $row['metricValues'][3]['value'],
                    'fetched_at' => $now,
                ];
            }, $rows);
            foreach (array_chunk($batch, 500) as $chunk) {
                DB::table('ga4_daily')->upsert($chunk, ['date', 'page_hash'], ['page_path', 'screen_page_views', 'sessions', 'active_users', 'engaged_sessions', 'fetched_at']);
            }
            $total += count($rows);
            $offset += $limit;
        } while (count($rows) === $limit);

        return $total;
    }
}
