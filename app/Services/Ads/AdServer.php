<?php

namespace App\Services\Ads;

use App\Models\AdCreative;
use App\Models\Media;
use App\Services\Analytics\VisitorId;
use App\Services\ContentCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Chooses the advert for a place on the page. First-party and contextual only: a campaign may target places,
 * sections and topics, never a person. Caps (total, daily, per-reader-per-day frequency) and the budget are
 * respected; impressions are counted only when the advert is actually on screen (see Tracker::adView).
 */
class AdServer
{
    public function __construct(private readonly ContentCache $cache) {}

    /**
     * @param  array{categories?: list<int>, tags?: list<int>}  $context  sections and topics of the page
     * @return array{creative_id: int, campaign_id: int, slot: string, size: string, width: int, height: int, image: string, alt: string, advertiser: string, click: string, token: string}|null
     */
    public function pick(string $slot, array $context = [], ?Request $request = null): ?array
    {
        if (! array_key_exists($slot, AdCreative::SLOT_SIZES)) {
            return null;
        }
        try {
            $candidates = $this->candidates($slot);
            if ($candidates === []) {
                return null;
            }
            $categories = array_map('intval', $context['categories'] ?? []);
            $tags = array_map('intval', $context['tags'] ?? []);
            $candidates = array_values(array_filter($candidates, fn (array $c) => self::matchesContext($c, $categories, $tags)));
            $candidates = $this->withinCaps($candidates, $request ?? request());
            if ($candidates === []) {
                return null;
            }

            $chosen = $this->weightedRandom($candidates);

            return $chosen + [
                'slot' => $slot,
                'token' => self::token($chosen['creative_id'], $slot),
                'click' => route('ad.click', ['creative' => $chosen['creative_id'], 'slot' => $slot, 'token' => self::token($chosen['creative_id'], $slot)]),
            ];
        } catch (Throwable $e) {
            // Advertising must never break a page.
            report($e);

            return null;
        }
    }

    /** Impressions billed per reader (browser), campaign and day at most (more is not a person reading). */
    public const MAX_COUNTED_VIEWS = 20;

    /** Impressions billed per network address, campaign and day at most (generous: many mobile readers share one). */
    public const MAX_COUNTED_VIEWS_PER_ADDRESS = 200;

    /**
     * Proof that this site rendered this creative in this slot on this day (checked for impressions and clicks).
     * Bound to the day, so a harvested token stops working after a day.
     */
    public static function token(int $creativeId, string $slot, ?string $day = null): string
    {
        return substr(hash_hmac('sha256', 'ad|'.$creativeId.'|'.$slot.'|'.($day ?? now()->toDateString()), (string) config('app.key')), 0, 32);
    }

    /** A token from today or yesterday (a page opened just before midnight). */
    public static function validToken(int $creativeId, string $slot, string $token): bool
    {
        return hash_equals(self::token($creativeId, $slot), $token)
            || hash_equals(self::token($creativeId, $slot, now()->subDay()->toDateString()), $token);
    }

    /** The creative's campaign id when the advert is approved and its campaign is running now, otherwise null. */
    public static function runningCampaignOf(int $creativeId): ?int
    {
        $campaignId = \App\Models\AdCreative::query()->whereKey($creativeId)->where('status', 'approved')
            ->whereHas('campaign', fn ($q) => $q->running())->value('campaign_id');

        return $campaignId !== null ? (int) $campaignId : null;
    }

    /** Approved creatives of running campaigns for a slot (cached briefly; editors' changes bump the cache). */
    private function candidates(string $slot): array
    {
        return $this->cache->remember('ads:slot:'.$slot, function () use ($slot) {
            $sizes = AdCreative::SLOT_SIZES[$slot];

            return AdCreative::query()->with(['media', 'campaign.advertiser'])
                ->where('status', 'approved')->whereIn('size', $sizes)
                ->whereHas('campaign', fn ($q) => $q->running())
                ->get()
                ->filter(fn (AdCreative $c) => Media::forSaleOnly($c->media)?->isPublic() === true && (empty($c->campaign->placements) || in_array($slot, $c->campaign->placements, true)))
                ->map(function (AdCreative $c) {
                    [$w, $h] = AdCreative::dimensions($c->size);

                    return [
                        'creative_id' => $c->id, 'campaign_id' => $c->campaign_id, 'size' => $c->size, 'width' => $w, 'height' => $h,
                        'image' => (string) $c->media->url($w * 2 > 1600 ? 1600 : $w * 2), 'alt' => (string) $c->media->alt,
                        'advertiser' => $c->campaign->advertiser->name, 'weight' => max(1, $c->campaign->weight),
                        'sections' => array_map('intval', $c->campaign->section_ids ?? []), 'tags' => array_map('intval', $c->campaign->tag_ids ?? []),
                        'impression_cap' => $c->campaign->impression_cap, 'daily_cap' => $c->campaign->daily_cap,
                        'frequency_cap' => $c->campaign->frequency_cap, 'budget_kobo' => $c->campaign->budget_kobo,
                        'pricing' => $c->campaign->pricing, 'rate_kobo' => $c->campaign->rate_kobo,
                    ];
                })->values()->all();
        }, 60, 120);
    }

    /** No targeting = run everywhere; otherwise the page must be in one of the sections or carry one of the topics. */
    private static function matchesContext(array $candidate, array $categories, array $tags): bool
    {
        if ($candidate['sections'] === [] && $candidate['tags'] === []) {
            return true;
        }

        return array_intersect($candidate['sections'], $categories) !== [] || array_intersect($candidate['tags'], $tags) !== [];
    }

    /** Drop campaigns that reached a cap or spent their budget, or that this reader has seen enough today. */
    private function withinCaps(array $candidates, Request $request): array
    {
        $campaignIds = array_values(array_unique(array_column($candidates, 'campaign_id')));
        $delivered = $this->cache->remember('ads:delivered:'.md5(implode(',', $campaignIds)), fn () => DB::table('ad_stats_daily')
            ->whereIn('campaign_id', $campaignIds)
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(CASE WHEN day = ? THEN impressions ELSE 0 END) AS today', [now()->toDateString()])
            ->get()->keyBy('campaign_id')->map(fn ($r) => ['impressions' => (int) $r->impressions, 'clicks' => (int) $r->clicks, 'today' => (int) $r->today])->all(), 30, 60);

        $needsFrequency = array_filter($candidates, fn (array $c) => $c['frequency_cap'] !== null);
        if ($needsFrequency !== []) {
            // This reader's own view count decides the advert: the page must not be kept for other readers.
            $request->attributes->set(\App\Http\Middleware\CacheAnonymousPages::PERSONAL, true);
        }
        $seen = $needsFrequency === [] ? [] : DB::table('ad_frequency')->where('day', now()->toDateString())->where('visitor', VisitorId::for($request))
            ->whereIn('campaign_id', array_column($needsFrequency, 'campaign_id'))->pluck('views', 'campaign_id')->map(fn ($v) => (int) $v)->all();

        return array_values(array_filter($candidates, function (array $c) use ($delivered, $seen) {
            $d = $delivered[$c['campaign_id']] ?? ['impressions' => 0, 'clicks' => 0, 'today' => 0];
            if ($c['impression_cap'] !== null && $d['impressions'] >= $c['impression_cap']) {
                return false;
            }
            if ($c['daily_cap'] !== null && $d['today'] >= $c['daily_cap']) {
                return false;
            }
            if ($c['frequency_cap'] !== null && ($seen[$c['campaign_id']] ?? 0) >= $c['frequency_cap']) {
                return false;
            }
            if ($c['budget_kobo'] !== null && $c['pricing'] !== 'flat') {
                $spent = $c['pricing'] === 'cpm' ? intdiv($d['impressions'] * $c['rate_kobo'], 1000) : $d['clicks'] * $c['rate_kobo'];
                if ($spent >= $c['budget_kobo']) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function weightedRandom(array $candidates): array
    {
        $total = array_sum(array_column($candidates, 'weight'));
        $roll = random_int(1, max(1, $total));
        foreach ($candidates as $candidate) {
            $roll -= $candidate['weight'];
            if ($roll <= 0) {
                return $candidate;
            }
        }

        return $candidates[0];
    }
}
