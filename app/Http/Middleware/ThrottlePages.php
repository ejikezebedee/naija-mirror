<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * "throttle:15,1" on a route limits that route. The framework counts all routes written like this together, so forty letters typed
 * in the shop's search used up the fifteen tries of the checkout. Routes that name what they count ("throttle:15,10,shop-withdraw")
 * still count together, and named limits (AppServiceProvider) stay as they are.
 */
final class ThrottlePages extends ThrottleRequests
{
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        if (! is_numeric($maxAttempts)) {
            // The framework tells a named limit by the number of arguments.
            return parent::handle(...array_slice(func_get_args(), 0, max(3, func_num_args())));
        }

        return parent::handle($request, $next, $maxAttempts, $decayMinutes, $prefix !== '' ? $prefix : self::page($request));
    }

    /** The route as it is written, so /shop/order/1 and /shop/order/2 are the same page. */
    private static function page(Request $request): string
    {
        $route = $request->route();

        return $route === null ? '' : 'page:'.sha1(implode('|', $route->methods()).' '.$route->uri()).':';
    }
}
