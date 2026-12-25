<?php

namespace App\Http\Middleware;

use App\Support\LookedAt;
use App\Support\ShopSwitch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Notes a product page in the visitor's own session (LookedAt). In front of the page cache, so ready-made pages count too. */
final class RememberProduct
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->getStatusCode() === 200 && $request->isMethod('GET') && $request->hasSession() && ShopSwitch::Looked->isOn()) {
            (new LookedAt($request->session()))->add((string) $request->route('slug'));
        }

        return $response;
    }
}
