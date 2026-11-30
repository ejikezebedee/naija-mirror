<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff who have not enrolled an authenticator are sent to enrolment before any
 * other newsroom page. (Enrolled staff complete the challenge before the session
 * is authenticated at all; see LoginController.)
 */
class EnsureMfaVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && config('newsroom.require_mfa') && ! $user->hasMfa() && ! $request->routeIs('admin.mfa.*')) {
            return redirect()->route('admin.mfa.setup');
        }

        return $next($request);
    }
}
