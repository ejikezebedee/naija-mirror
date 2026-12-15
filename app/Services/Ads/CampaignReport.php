<?php

namespace App\Services\Ads;

use App\Models\AdCampaign;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Delivery figures of one campaign, as advertisers and staff see them: viewable impressions and clicks per day and
 * per advert, the cost so far (never above the budget) and what is left of the budget. Aggregates only: nothing
 * about any reader is stored or shown.
 */
final class CampaignReport
{
    /**
     * @return array{daily: Collection<int, \stdClass>, byCreative: Collection<int|string, \stdClass>, impressions: int, clicks: int, ctr: float|null, earned_kobo: int, budget_left_kobo: int|null}
     */
    public static function for(AdCampaign $campaign, int $days = 90): array
    {
        $daily = DB::table('ad_stats_daily')->where('campaign_id', $campaign->id)->groupBy('day')
            ->selectRaw('day, SUM(impressions) AS impressions, SUM(clicks) AS clicks')->orderByDesc('day')->limit($days)->get();
        $byCreative = DB::table('ad_stats_daily')->where('campaign_id', $campaign->id)->groupBy('creative_id')
            ->selectRaw('creative_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks')->get()->keyBy('creative_id');
        $totals = DB::table('ad_stats_daily')->where('campaign_id', $campaign->id)
            ->selectRaw('COALESCE(SUM(impressions), 0) AS impressions, COALESCE(SUM(clicks), 0) AS clicks')->first();
        $impressions = (int) ($totals->impressions ?? 0);
        $clicks = (int) ($totals->clicks ?? 0);
        $earned = $campaign->earnedKobo($impressions, $clicks);

        return [
            'daily' => $daily,
            'byCreative' => $byCreative,
            'impressions' => $impressions,
            'clicks' => $clicks,
            'ctr' => $impressions > 0 ? round(100 * $clicks / $impressions, 2) : null,
            'earned_kobo' => $earned,
            'budget_left_kobo' => $campaign->budget_kobo !== null && $campaign->pricing !== 'flat' ? max(0, $campaign->budget_kobo - $earned) : null,
        ];
    }

    /** CSV rows (day, advert, size, place, impressions, clicks, CTR) for one campaign, oldest first. */
    public static function csv(AdCampaign $campaign): \Closure
    {
        return function () use ($campaign) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['date_utc', 'advert', 'size', 'place', 'impressions_viewable', 'clicks', 'ctr_percent']);
            $rows = DB::table('ad_stats_daily')->join('ad_creatives', 'ad_creatives.id', '=', 'ad_stats_daily.creative_id')
                ->where('ad_stats_daily.campaign_id', $campaign->id)->orderBy('day')
                ->select('day', 'ad_creatives.name', 'ad_creatives.size', 'slot', 'impressions', 'clicks')->cursor();
            foreach ($rows as $r) {
                fputcsv($out, [$r->day, self::csvSafe($r->name), $r->size, $r->slot, $r->impressions, $r->clicks,
                    $r->impressions ? round(100 * $r->clicks / $r->impressions, 2) : 0]);
            }
            fclose($out);
        };
    }

    /** A cell a spreadsheet would run as a formula is prefixed with a quote. */
    public static function csvSafe(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
