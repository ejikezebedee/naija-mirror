<?php

namespace App\Http\Controllers\Public;

use App\Models\AdCreative;
use App\Services\Ads\AdServer;
use App\Services\Analytics\BotDetector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An advert click: counted, then sent on to the advertiser's stored address. Only the signed (creative, slot)
 * pairs this site rendered are accepted, and only the creative's own URL is ever used: no open redirect.
 */
class AdClickController
{
    public function __invoke(int $creative, string $slot, string $token, BotDetector $bots): RedirectResponse
    {
        abort_unless(array_key_exists($slot, AdCreative::SLOT_SIZES) && hash_equals(AdServer::token($creative, $slot), $token), 404);
        $ad = AdCreative::query()->whereKey($creative)->where('status', 'approved')->first(['id', 'campaign_id', 'click_url']);
        abort_if($ad === null, 404);

        if (! $bots->isBot(request()->userAgent())) {
            try {
                DB::table('ad_stats_daily')->upsert(
                    [['day' => now()->toDateString(), 'creative_id' => $ad->id, 'slot' => $slot, 'campaign_id' => $ad->campaign_id, 'clicks' => 1]],
                    ['day', 'creative_id', 'slot'], ['clicks' => DB::raw('clicks + 1')],
                );
            } catch (Throwable $e) {
                report($e);
            }
        }

        return redirect()->away($ad->click_url, 302)->withHeaders(['X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'origin']);
    }
}
