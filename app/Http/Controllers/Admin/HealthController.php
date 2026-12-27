<?php

namespace App\Http\Controllers\Admin;

use App\Services\Health\Faults;
use App\Services\Health\SiteHealth;
use App\Support\ShopSwitch;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** How the site runs: numbers only, for administrators. */
final class HealthController
{
    public function index(SiteHealth $health, Faults $faults): View
    {
        Gate::authorize('health.view');
        $hour = array_column(array_map(fn (array $one) => [$one['what'].'|'.$one['where'], $one['times']], $faults->since(60)), 1, 0);

        return view('admin.health', ['troubles' => $health->troubles(), 'told' => $health->told(), 'emails' => ShopSwitch::Health->isOn(), 'address' => SiteHealth::address() !== null,
            'failed' => $health->failed(), 'failedAll' => $health->failedSince(null), 'waiting' => $health->waiting(), 'signIns' => ['the last 15 minutes' => $health->signIns(SiteHealth::SIGN_IN_MINUTES), 'the last 24 hours' => $health->signIns(1440)],
            'faults' => array_slice($faults->since(1440), 0, 50), 'hour' => $hour]);
    }
}
