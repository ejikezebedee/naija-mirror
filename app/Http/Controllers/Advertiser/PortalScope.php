<?php

namespace App\Http\Controllers\Advertiser;

use App\Http\Middleware\AdvertiserAccess;
use App\Models\AdCampaign;
use App\Models\Advertiser;
use Illuminate\Http\Request;

/**
 * Everything in the portal is scoped to the signed-in person's advertiser. Another company's record answers
 * "not found" (404), so the portal does not even reveal that it exists.
 */
trait PortalScope
{
    protected function advertiser(Request $request): Advertiser
    {
        $advertiser = $request->attributes->get(AdvertiserAccess::ATTRIBUTE);
        abort_unless($advertiser instanceof Advertiser, 403);

        return $advertiser;
    }

    protected function ownCampaign(Request $request, int $id): AdCampaign
    {
        return AdCampaign::query()->whereKey($id)->where('advertiser_id', $this->advertiser($request)->id)->firstOrFail();
    }
}
