<?php

namespace App\Services\Seo;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Google Search totals for the SEO page (register item ENG-08: real data only), summed from the Search Console rows the
 * site has received (search_console_daily, filled by SyncGoogleData once the owner connects Google). Nothing is
 * estimated: with no rows the page says so; the dates shown are those of the rows, and the time they were fetched.
 */
class SearchPerformance
{
    public const DAYS = 28;

    /**
     * @return array{clicks: int, impressions: int, ctr: float, position: float, from: Carbon, to: Carbon, fetched: ?Carbon, days: int}|null
     */
    public function summary(): ?array
    {
        $rows = DB::table('search_console_daily')->where('date', '>=', now()->subDays(self::DAYS)->toDateString());
        $totals = (clone $rows)->selectRaw('SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(position * impressions) AS weighted, MIN(date) AS first_day, MAX(date) AS last_day, MAX(fetched_at) AS fetched')->first();
        if ($totals === null || $totals->first_day === null) {
            return null;
        }
        $impressions = (int) $totals->impressions;

        return [
            'clicks' => (int) $totals->clicks,
            'impressions' => $impressions,
            // Click rate and average position of the whole period: the position weighted by impressions, as Search Console does.
            'ctr' => $impressions > 0 ? (int) $totals->clicks / $impressions : 0.0,
            'position' => $impressions > 0 ? (float) $totals->weighted / $impressions : 0.0,
            'from' => Carbon::parse((string) $totals->first_day),
            'to' => Carbon::parse((string) $totals->last_day),
            'fetched' => $totals->fetched ? Carbon::parse((string) $totals->fetched) : null,
            'days' => self::DAYS,
        ];
    }
}
