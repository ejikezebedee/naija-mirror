<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use App\Models\Integration;
use App\Services\Analytics\GeoIp;
use App\Services\Analytics\Report;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Aggregate audience reporting. Three clearly separated sources, each with its own
 * definition and freshness: first-party request counts, Search Console, and GA4.
 * Nothing is estimated or filled in: a source without data says so.
 */
class AnalyticsController
{
    public function index(Request $request): View
    {
        Gate::authorize('analytics.view');
        [$from, $to] = $this->range($request);
        $articleId = $request->validate(['article' => ['nullable', 'integer', 'exists:articles,id']])['article'] ?? null;
        $report = new Report($from, $to, $articleId ? (int) $articleId : null);

        $internalDaily = DB::table('article_views')
            ->selectRaw('day, SUM(views) AS requests, SUM(bot_views) AS automated')
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('day')->orderByDesc('day')->get();

        $internalTop = DB::table('article_views')
            ->join('articles', 'articles.id', '=', 'article_views.article_id')
            ->selectRaw('articles.id, articles.title, articles.slug, SUM(article_views.views) AS requests, SUM(article_views.bot_views) AS automated')
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('articles.id', 'articles.title', 'articles.slug')
            ->orderByDesc('requests')->limit(25)->get();

        $scTotals = DB::table('search_console_daily')->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('SUM(clicks) AS clicks, SUM(impressions) AS impressions, COUNT(*) AS row_count')->first();
        $scTop = DB::table('search_console_daily')->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('page, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(position * impressions) / NULLIF(SUM(impressions), 0) AS position')
            ->groupBy('page')->orderByDesc('clicks')->limit(25)->get();

        $range = [$from->toDateString(), $to->toDateString()];
        $queryRows = fn () => DB::table('search_console_queries')->whereBetween('date', $range);
        $scQueries = $queryRows()->selectRaw('query, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(position * impressions) / NULLIF(SUM(impressions), 0) AS position')
            ->groupBy('query')->orderByDesc('clicks')->orderByDesc('impressions')->limit(25)->get();
        $scDevices = $queryRows()->selectRaw('device, SUM(clicks) AS clicks, SUM(impressions) AS impressions')->groupBy('device')->orderByDesc('clicks')->get();
        $scCountries = $queryRows()->selectRaw('country, SUM(clicks) AS clicks, SUM(impressions) AS impressions')->groupBy('country')->orderByDesc('clicks')->limit(10)->get();
        // The newest reading for each page and device (rows are append-only).
        $latestSpeed = DB::table('pagespeed_results')->selectRaw('MAX(id) AS id')->groupBy('url_hash', 'strategy');
        $speed = DB::table('pagespeed_results')->whereIn('id', $latestSpeed)->orderBy('url')->orderBy('strategy')->limit(30)->get();

        $gaTotals = DB::table('ga4_daily')->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('SUM(screen_page_views) AS views, SUM(sessions) AS sessions, SUM(engaged_sessions) AS engaged, COUNT(*) AS row_count')->first();
        $gaTop = DB::table('ga4_daily')->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('page_path, SUM(screen_page_views) AS views, SUM(sessions) AS sessions')
            ->groupBy('page_path')->orderByDesc('views')->limit(25)->get();

        return view('admin.analytics', [
            'from' => $from, 'to' => $to,
            'report' => $report, 'story' => $articleId ? Article::query()->find($articleId) : null,
            'live' => Report::live(),
            'geoIpReady' => is_file(GeoIp::path()),
            'internalDaily' => $internalDaily, 'internalTop' => $internalTop,
            'scTotals' => $scTotals, 'scTop' => $scTop, 'searchConsole' => Integration::for('search_console'),
            'gaTotals' => $gaTotals, 'gaTop' => $gaTop, 'ga4' => Integration::for('ga4'),
            'scQueries' => $scQueries, 'scDevices' => $scDevices, 'scCountries' => $scCountries, 'scQueryFeed' => Integration::for('search_console_queries'),
            'scSitemaps' => DB::table('search_console_sitemaps')->orderBy('path')->get(), 'speed' => $speed,
            'googleConnected' => Integration::for('google')->isConnected(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('analytics.view');
        [$from, $to] = $this->range($request);
        $source = $request->validate(['source' => ['required', 'in:readers,internal,search_console,search_console_queries,ga4']])['source'];

        return response()->streamDownload(function () use ($source, $from, $to) {
            $out = fopen('php://output', 'w');
            $range = [$from->toDateString(), $to->toDateString()];
            if ($source === 'readers') {
                fputcsv($out, ['date_utc', 'path', 'article_id', 'title', 'views', 'daily_visitors', 'read_to_end']);
                $rows = DB::table('analytics_pages_daily')->leftJoin('articles', 'articles.id', '=', 'analytics_pages_daily.article_id')
                    ->whereBetween('day', $range)->orderBy('day')->orderByDesc('views')
                    ->select('day', 'path', 'article_id', 'articles.title', 'views', 'visitors', 'completions')->cursor();
                foreach ($rows as $r) {
                    fputcsv($out, [$r->day, self::csvSafe($r->path), $r->article_id, self::csvSafe($r->title), $r->views, $r->visitors, $r->completions]);
                }
            } elseif ($source === 'internal') {
                fputcsv($out, ['date_utc', 'article_id', 'title', 'requests_all', 'requests_automated_heuristic']);
                $rows = DB::table('article_views')->join('articles', 'articles.id', '=', 'article_views.article_id')
                    ->whereBetween('day', $range)->orderBy('day')->select('day', 'article_id', 'articles.title', 'views', 'bot_views')->cursor();
                foreach ($rows as $r) {
                    fputcsv($out, [$r->day, $r->article_id, self::csvSafe($r->title), $r->views, $r->bot_views]);
                }
            } elseif ($source === 'search_console') {
                fputcsv($out, ['date', 'page', 'clicks', 'impressions', 'ctr', 'average_position', 'fetched_at_utc']);
                foreach (DB::table('search_console_daily')->whereBetween('date', $range)->orderBy('date')->cursor() as $r) {
                    fputcsv($out, [$r->date, self::csvSafe($r->page), $r->clicks, $r->impressions, $r->ctr, $r->position, $r->fetched_at]);
                }
            } elseif ($source === 'search_console_queries') {
                fputcsv($out, ['date', 'query', 'device', 'country', 'clicks', 'impressions', 'ctr', 'average_position', 'fetched_at_utc']);
                foreach (DB::table('search_console_queries')->whereBetween('date', $range)->orderBy('date')->orderBy('id')->cursor() as $r) {
                    fputcsv($out, [$r->date, self::csvSafe($r->query), self::csvSafe($r->device), self::csvSafe($r->country), $r->clicks, $r->impressions, $r->ctr, $r->position, $r->fetched_at]);
                }
            } else {
                fputcsv($out, ['date', 'page_path', 'screen_page_views', 'sessions', 'active_users', 'engaged_sessions', 'fetched_at_utc']);
                foreach (DB::table('ga4_daily')->whereBetween('date', $range)->orderBy('date')->cursor() as $r) {
                    fputcsv($out, [$r->date, self::csvSafe($r->page_path), $r->screen_page_views, $r->sessions, $r->active_users, $r->engaged_sessions, $r->fetched_at]);
                }
            }
            fclose($out);
        }, 'naija-mirror-'.$source.'-'.$from->toDateString().'-'.$to->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $to = isset($data['to']) ? Carbon::parse($data['to'], 'UTC') : now('UTC');
        $from = isset($data['from']) ? Carbon::parse($data['from'], 'UTC') : $to->copy()->subDays(27);
        if ($from->diffInDays($to) > 500) {
            $from = $to->copy()->subDays(500);
        }

        return [$from->startOfDay(), $to->startOfDay()];
    }

    /** Neutralise spreadsheet formula injection in exported text cells. */
    private static function csvSafe(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
