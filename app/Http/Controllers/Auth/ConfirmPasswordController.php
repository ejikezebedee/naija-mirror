<?php

namespace App\Http\Controllers\Auth;

use App\Http\Middleware\RequirePasswordToReplaceMfa;
use App\Services\AuditLogger;
use App\Services\Security\PasswordReauth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Confirm your password" (Laravel's password.confirm pattern), for staff and advertiser accounts alike. Routes that
 * change how someone signs in send people here first (SEC-M1): replacing an authenticator, renewing recovery codes and
 * resetting another person's two-step sign-in. A confirmation lasts TIMEOUT seconds for this session only.
 */
class ConfirmPasswordController
{
    /** Fifteen minutes: long enough to finish the change, short enough that an unattended session soon asks again. */
    public const TIMEOUT = 900;

    /** The middleware for a route that needs a fresh confirmation. */
    public const MIDDLEWARE = 'password.confirm:password.confirm,'.self::TIMEOUT;

    /** The same, but only for an account that already has an authenticator (the two-step set-up pages). */
    public const REPLACE_MIDDLEWARE = RequirePasswordToReplaceMfa::class.':password.confirm,'.self::TIMEOUT;

    public function __construct(private readonly PasswordReauth $reauth, private readonly AuditLogger $audit) {}

    public function show(): View
    {
        return view('auth.confirm-password');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:200']]);
        $user = $request->user();
        $this->reauth->verify($user, $data['password'], 'password');

        // What Laravel's Session\Store::passwordConfirmed() writes; RequirePassword reads it.
        $request->session()->put('auth.password_confirmed_at', now()->unix());
        $this->audit->record('auth.password_confirmed', $user, [], $user);

        return redirect()->intended(LoginController::homeFor($user));
    }
}
