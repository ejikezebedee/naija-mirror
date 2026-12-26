<?php

namespace App\Http\Middleware;

use App\Support\Cart;
use App\Support\ShopSwitch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the cart of somebody without an account outlive the session: an encrypted cookie holds what is in it, and nothing about
 * the person. Only on the pages of the cart, the orders and the design studio, so no other page sends or sets it. A signed-in
 * customer's cart is with the account instead, and the cookie goes.
 */
final class KeepCart
{
    public const COOKIE = 'nm-cart';

    /** Days after the last change; as long as the designs of a visitor (App\Services\Studio\Studio::KEPT). */
    public const DAYS = 30;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }
        $kept = $request->cookie(self::COOKIE);
        if (is_string($kept) && self::isOn($request)) {
            (new Cart($request->session()))->unpack($kept);
        }
        $response = $next($request);
        // A new Cart: it brings itself in line with the account only once, and the request may have signed somebody in or out.
        $now = self::isOn($request) ? (new Cart($request->session()))->pack() : null;
        if ($now !== null && ($now !== $kept || $request->isMethod('GET'))) {
            $response->headers->setCookie(cookie(self::COOKIE, $now, self::DAYS * 1440));
        } elseif ($now === null && $kept !== null) {
            $response->headers->setCookie(cookie()->forget(self::COOKIE));
        }

        return $response;
    }

    /** How long this browser remembers the cart, in minutes, for the number beside "Your cart". */
    public static function minutes(Request $request): int
    {
        return self::isOn($request) ? self::DAYS * 1440 : (int) config('session.lifetime');
    }

    private static function isOn(Request $request): bool
    {
        return ShopSwitch::Baskets->isOn() && ! $request->session()->has('reader_hash');
    }
}
