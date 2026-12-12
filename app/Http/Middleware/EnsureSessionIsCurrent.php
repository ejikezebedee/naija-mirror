<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends sessions that were revoked ("sign out everywhere", role change, deactivation)
 * by comparing the session's epoch with the user's current epoch.
 */
class EnsureSessionIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null) {
            $sessionEpoch = $request->session()->get('auth.epoch');
            if (! $user->is_active || $user->is_system || $sessionEpoch === null || (int) $sessionEpoch !== (int) $user->session_epoch) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors(['email' => 'Your session has ended. Please sign in again.']);
            }
        }

        return $next($request);
    }
}
