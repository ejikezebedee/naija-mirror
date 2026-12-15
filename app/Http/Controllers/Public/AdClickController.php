<?php

namespace App\Http\Controllers\Public;

use App\Models\AdCreative;
use App\Services\Ads\AdServer;
use App\Services\Analytics\BotDetector;
use App\Services\Analytics\VisitorId;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An advert click: counted (once per network address, advert and day, while the campaign runs, after a viewable impression), then sent on to the advertiser's stored address. Only the signed (creative, slot)
 * pairs this site rendered are accepted, and only the creative's own URL is ever used: no open redirect.
 */
class AdClickController
{
    public function __invoke(Request $request, int $creative, string $slot, string $token, BotDetector $bots): RedirectResponse
    {
        abort_unless(array_key_exists($slot, AdCreative::SLOT_SIZES) && AdServer::validToken($creative, $slot, $token), 404);
        $ad = AdCreative::query()->whereKey($creative)->where('status', 'approved')->first(['id', 'campaign_id', 'click_url']);
        abort_if($ad === null, 404);

        // Counted while the campaign runs, once per network address, advert and day (repeated clicks are not billed;
        // keyed on the address because a browser name is trivially changed). And only after the advert was really on
        // that network's screen today (a viewable impression recorded by Tracker::adView): a click with no view first
        // is a script or a copied link, not a reader, so it is forwarded but not billed.
        $address = VisitorId::forAddress($request);
        $countable = ! $bots->isBot($request->userAgent()) && AdServer::runningCampaignOf($ad->id) !== null
            && DB::table('ad_frequency')->where(['day' => now()->toDateString(), 'visitor' => $address, 'campaign_id' => $ad->campaign_id])->exists()
            && DB::table('analytics_marks')->insertOrIgnore(['day' => now()->toDateString(), 'mark' => sha1('adclick|'.$address.'|'.$ad->id)]) > 0;
        if ($countable) {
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
