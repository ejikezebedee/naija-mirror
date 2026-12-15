<?php

namespace App\Http\Middleware;

use App\Models\Advertiser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The advertiser portal (/advertiser): only accounts with the advertiser role that belong to an active advertiser.
 * Newsroom staff are refused here (they use the advertising manager), and advertisers are refused in the newsroom
 * (EditorialAccess: the role holds no newsroom permission). The advertiser is put on the request so that every
 * portal query is scoped to it. Two-step verification is required as for staff.
 */
class AdvertiserAccess
{
    public const ATTRIBUTE = 'portal.advertiser';

    public function handle(Request $request, Closure $next): Response
    {
        $advertiser = Advertiser::forUser($request->user());
        abort_if($advertiser === null, 403, 'This page is for advertiser accounts.');
        $request->attributes->set(self::ATTRIBUTE, $advertiser);

        if (config('newsroom.require_mfa') && ! $request->user()->hasMfa() && ! $request->routeIs('advertiser.security*')) {
            return redirect()->route('advertiser.security');
        }

        return $next($request);
    }
}
