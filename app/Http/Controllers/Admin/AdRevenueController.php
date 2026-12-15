<?php

namespace App\Http\Controllers\Admin;

use App\Services\Ads\Networks\AdNetworks;
use App\Services\Ads\RevenueReport;
use App\Services\Payments\Payments;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Advertising revenue for the owner and finance: by month and advertiser, plus the (switched-off) providers. */
class AdRevenueController
{
    public function index(): View
    {
        Gate::authorize('ads.revenue');

        return view('admin.ads.revenue', [
            'report' => RevenueReport::build(),
            'payments' => Payments::all(),
            'activePayment' => Payments::active(),
            'networks' => AdNetworks::all(),
        ]);
    }
}
