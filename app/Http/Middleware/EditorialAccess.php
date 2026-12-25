<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\LoginController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EditorialAccess
{
    /** The only pages of the office for people who work in the shop and not in the newsroom. Each page checks its own right too. */
    private const SHOP_PAGES = ['admin.shop', 'admin.shop.*', 'admin.account', 'admin.account.*', 'admin.passkeys.*', 'admin.mfa.*', 'admin.notifications', 'admin.notifications.*', 'admin.search'];

    /** The only pages for a person at a supplier. */
    private const SUPPLIER_PAGES = ['admin.supply', 'admin.supply.*', 'admin.account', 'admin.account.*', 'admin.passkeys.*', 'admin.mfa.*', 'admin.notifications', 'admin.notifications.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user?->canAccess('newsroom.access')) {
            return $next($request);
        }
        if ($user?->canAccess('shop.supplier')) {
            abort_unless($request->routeIs('admin.dashboard', ...self::SUPPLIER_PAGES), 403);

            return $request->routeIs('admin.dashboard') ? redirect()->to(LoginController::homeFor($user)) : $next($request);
        }
        abort_unless((bool) $user?->canAccess('shop.enter'), 403);
        if ($request->routeIs('admin.dashboard')) {
            return redirect()->to(LoginController::homeFor($user));
        }
        abort_unless($request->routeIs(...self::SHOP_PAGES) || ($request->routeIs('admin.audit', 'admin.audit.*') && $user->canAccess('audit.view')), 403);

        return $next($request);
    }
}
