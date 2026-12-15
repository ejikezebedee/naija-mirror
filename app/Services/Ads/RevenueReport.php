<?php

namespace App\Services\Ads;

use App\Models\AdCampaign;
use App\Models\AdInvoice;
use Illuminate\Support\Facades\DB;

/**
 * Advertising revenue by month and by advertiser (UTC months):
 *   delivered  value of what was shown, at each campaign's agreed price, never above its budget
 *              (cost-per-thousand and per-click from the delivery counts; a flat fee in its first month of delivery)
 *   invoiced   total of invoices issued (including VAT) in the month
 *   paid       total of invoices marked paid in the month
 *   outstanding issued and not yet paid (overdue when past the due date)
 * Money is integer kobo. "Delivered" is not money received: only "paid" is.
 */
final class RevenueReport
{
    /**
     * @return array{months: array<string, array{delivered: int, invoiced: int, paid: int}>, advertisers: array<int, array{name: string, delivered: int, invoiced: int, paid: int, outstanding: int}>, outstanding: int, overdue: int, totals: array{delivered: int, invoiced: int, paid: int}}
     */
    public static function build(int $monthsBack = 12): array
    {
        $months = [];
        for ($i = $monthsBack - 1; $i >= 0; $i--) {
            $months[now()->startOfMonth()->subMonthsNoOverflow($i)->format('Y-m')] = ['delivered' => 0, 'invoiced' => 0, 'paid' => 0];
        }
        $advertisers = [];

        // Delivered value: cumulative per campaign, month by month, so the budget cap applies across months.
        $rows = DB::table('ad_stats_daily')->selectRaw('campaign_id, SUBSTR(day, 1, 7) AS month, SUM(impressions) AS impressions, SUM(clicks) AS clicks')
            ->groupBy('campaign_id', DB::raw('SUBSTR(day, 1, 7)'))->orderBy('month')->get()->groupBy('campaign_id');
        $campaigns = AdCampaign::query()->with('advertiser')->whereIn('id', $rows->keys())->get()->keyBy('id');
        foreach ($rows as $campaignId => $byMonth) {
            $campaign = $campaigns[$campaignId] ?? null;
            if ($campaign === null) {
                continue;
            }
            self::touch($advertisers, $campaign->advertiser_id, $campaign->advertiser->name);
            [$impressions, $clicks, $before] = [0, 0, 0];
            foreach ($byMonth as $row) {
                $impressions += (int) $row->impressions;
                $clicks += (int) $row->clicks;
                $cumulative = $campaign->earnedKobo($impressions, $clicks);
                $value = $cumulative - $before;
                $before = $cumulative;
                $advertisers[$campaign->advertiser_id]['delivered'] += $value;
                if (isset($months[$row->month])) {
                    $months[$row->month]['delivered'] += $value;
                }
            }
        }

        [$outstanding, $overdue] = [0, 0];
        $invoices = AdInvoice::query()->with('advertiser')->whereIn('status', ['issued', 'paid'])->get();
        foreach ($invoices as $invoice) {
            $total = $invoice->totalKobo();
            self::touch($advertisers, $invoice->advertiser_id, $invoice->advertiser->name);
            $advertisers[$invoice->advertiser_id]['invoiced'] += $total;
            $issued = $invoice->issued_on?->format('Y-m');
            if ($issued !== null && isset($months[$issued])) {
                $months[$issued]['invoiced'] += $total;
            }
            if ($invoice->status === 'paid') {
                $advertisers[$invoice->advertiser_id]['paid'] += $total;
                $paid = $invoice->paid_on?->format('Y-m');
                if ($paid !== null && isset($months[$paid])) {
                    $months[$paid]['paid'] += $total;
                }
            } else {
                $advertisers[$invoice->advertiser_id]['outstanding'] += $total;
                $outstanding += $total;
                if ($invoice->due_on !== null && $invoice->due_on->lt(now()->startOfDay())) {
                    $overdue += $total;
                }
            }
        }
        uasort($advertisers, fn (array $a, array $b) => $b['delivered'] <=> $a['delivered'] ?: strcmp($a['name'], $b['name']));

        return [
            'months' => $months,
            'advertisers' => $advertisers,
            'outstanding' => $outstanding,
            'overdue' => $overdue,
            'totals' => [
                'delivered' => array_sum(array_column($months, 'delivered')),
                'invoiced' => array_sum(array_column($months, 'invoiced')),
                'paid' => array_sum(array_column($months, 'paid')),
            ],
        ];
    }

    /** @param array<int, array{name: string, delivered: int, invoiced: int, paid: int, outstanding: int}> $advertisers */
    private static function touch(array &$advertisers, int $id, string $name): void
    {
        $advertisers[$id] ??= ['name' => $name, 'delivered' => 0, 'invoiced' => 0, 'paid' => 0, 'outstanding' => 0];
    }
}
