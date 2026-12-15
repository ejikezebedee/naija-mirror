<?php

namespace App\Http\Controllers\Advertiser;

use App\Models\AdCampaign;
use App\Models\AdInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** The advertiser's start page: their campaigns with delivery so far, and invoices to pay. */
class DashboardController
{
    use PortalScope;

    public function index(Request $request): View
    {
        $advertiser = $this->advertiser($request);
        $campaigns = AdCampaign::query()->where('advertiser_id', $advertiser->id)->withCount('creatives')->latest()->get();
        $stats = DB::table('ad_stats_daily')->whereIn('campaign_id', $campaigns->pluck('id'))->groupBy('campaign_id')
            ->selectRaw('campaign_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks')->get()->keyBy('campaign_id');
        $unpaid = AdInvoice::query()->where('advertiser_id', $advertiser->id)->where('status', 'issued')->get();

        return view('advertiser.dashboard', [
            'advertiser' => $advertiser,
            'campaigns' => $campaigns,
            'stats' => $stats,
            'unpaid' => $unpaid,
        ]);
    }
}
