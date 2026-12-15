<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * Laravel's password.confirm, for the two-step set-up pages: an account that already has an authenticator must type
 * its password again before it can see a new key or replace the authenticator (SEC-M1). An account enrolling for the
 * first time (just after signing in with its password, or after an invitation) has nothing to replace and is not asked.
 */
class RequirePasswordToReplaceMfa extends RequirePassword
{
    /**
     * @param  Request  $request
     * @param  string|null  $redirectToRoute
     * @param  string|int|null  $passwordTimeoutSeconds
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        if ($request->user()?->hasMfa() !== true) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
