<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Security\Passkeys;
use App\Services\Security\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Two-step staff sign-in. The session is only authenticated after the password
 * AND (for enrolled staff) a TOTP code, a recovery code or one of their passkeys have been verified;
 * or, without the password, after one of their passkeys with user verification (fingerprint, face or
 * device PIN), which is itself two factors.
 */
class LoginController
{
    private const PENDING_KEY = 'login.pending';

    public function __construct(private readonly AuditLogger $audit, private readonly Totp $totp, private readonly Passkeys $passkeys) {}

    public function form(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:200'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $throttleKey = 'login:'.hash('sha256', $email).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, config('newsroom.login_max_attempts'))) {
            $this->audit->record('auth.locked', 'Sign-in throttled', ['email_hash' => substr(hash('sha256', $email), 0, 16)]);

            throw ValidationException::withMessages([
                'email' => 'Too many sign-in attempts. Try again in '.ceil(RateLimiter::availableIn($throttleKey) / 60).' minutes.',
            ]);
        }

        $user = User::query()->where('email', $email)->first();
        // Always run a hash comparison so response time does not reveal whether the account exists.
        static $dummyHash = null;
        $dummyHash ??= Hash::make('timing-equaliser');
        $valid = Hash::check($data['password'], $user?->password ?? $dummyHash);

        if (! $user || ! $valid || ! self::maySignIn($user)) {
            RateLimiter::hit($throttleKey, config('newsroom.login_decay_seconds'));
            $this->audit->record('auth.failed', $user ?? 'Unknown account', ['reason' => $user ? ($valid ? 'no_access' : 'password') : 'unknown_email']);

            throw ValidationException::withMessages(['email' => 'Invalid sign-in details.']);
        }

        RateLimiter::clear($throttleKey);

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $data['password']])->saveQuietly();
        }

        if ($user->hasMfa()) {
            $request->session()->regenerate();
            $request->session()->put(self::PENDING_KEY, ['id' => $user->id, 'expires' => now()->addMinutes(5)->timestamp]);

            return redirect()->route('login.mfa');
        }

        return $this->complete($request, $user, 'password');
    }

    public function challengeForm(Request $request): View|RedirectResponse
    {
        $user = $this->pendingUser($request);

        return $user ? view('auth.mfa', ['hasPasskeys' => $user->passkeys()->exists()]) : redirect()->route('login');
    }

    public function challenge(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if ($user === null) {
            return redirect()->route('login')->withErrors(['email' => 'Your sign-in attempt expired. Please start again.']);
        }

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:12', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:20'],
        ]);

        // Two limiters: per user+IP (5 per 15 min) stops a single source quickly; per account (20 per hour)
        // stops someone who holds the password from guessing codes by rotating IP addresses.
        $throttleKey = 'mfa:'.$user->id.'|'.$request->ip();
        $accountKey = 'mfa-account:'.$user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, 5) || RateLimiter::tooManyAttempts($accountKey, 20)) {
            $request->session()->forget(self::PENDING_KEY);
            $this->audit->record('auth.locked', $user, ['stage' => 'mfa']);

            return redirect()->route('login')->withErrors(['email' => 'Too many verification attempts. Try again later.']);
        }

        $method = null;
        if (filled($data['code'] ?? null) && $this->totp->verifyForUser($user, $data['code'])) {
            $method = 'totp';
        } elseif (filled($data['recovery_code'] ?? null) && $this->totp->useRecoveryCode($user, $data['recovery_code'])) {
            $method = 'recovery_code';
            $this->audit->record('auth.recovery_code_used', $user, ['remaining' => count($user->fresh()->mfa_recovery_codes ?? [])], $user);
        }

        if ($method === null) {
            RateLimiter::hit($throttleKey, 900);
            RateLimiter::hit($accountKey, 3600);
            $this->audit->record('auth.mfa_failed', $user, [], $user);

            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the time on your device and try again.']);
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($accountKey);
        $request->session()->forget(self::PENDING_KEY);

        return $this->complete($request, $user, $method);
    }

    /** Sign in with a passkey (no password): options for the browser. */
    public function passkeyOptions(Request $request): JsonResponse
    {
        return response()->json(json_decode($this->passkeys->requestOptions(null, $request->session(), 'login'), true));
    }

    public function passkeyLogin(Request $request): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'string', 'max:65536']]);
        $throttleKey = 'passkey-login:'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            throw ValidationException::withMessages(['passkey' => 'Too many sign-in attempts. Try again later.']);
        }
        try {
            $user = $this->passkeys->verify($data['credential'], $request->session(), 'login')->user;
            if (! self::maySignIn($user)) {
                throw ValidationException::withMessages(['passkey' => 'This account has no newsroom access.']);
            }
        } catch (ValidationException $e) {
            RateLimiter::hit($throttleKey, 900);
            $this->audit->record('auth.failed', 'Passkey sign-in', ['reason' => 'passkey']);
            throw $e;
        }
        RateLimiter::clear($throttleKey);

        return response()->json(['redirect' => $this->complete($request, $user, 'passkey')->getTargetUrl()]);
    }

    /** The second step with one of the user's passkeys instead of a code. */
    public function mfaPasskeyOptions(Request $request): JsonResponse
    {
        $user = $this->pendingUser($request);
        abort_if($user === null, 419, 'Your sign-in attempt expired. Please start again.');

        return response()->json(json_decode($this->passkeys->requestOptions($user, $request->session(), 'mfa'), true));
    }

    public function mfaPasskey(Request $request): JsonResponse
    {
        $user = $this->pendingUser($request);
        if ($user === null) {
            throw ValidationException::withMessages(['passkey' => 'Your sign-in attempt expired. Please start again.']);
        }
        $data = $request->validate(['credential' => ['required', 'string', 'max:65536']]);
        $throttleKey = 'mfa:'.$user->id.'|'.$request->ip();
        $accountKey = 'mfa-account:'.$user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, 5) || RateLimiter::tooManyAttempts($accountKey, 20)) {
            $request->session()->forget(self::PENDING_KEY);
            $this->audit->record('auth.locked', $user, ['stage' => 'mfa', 'method' => 'passkey']);
            throw ValidationException::withMessages(['passkey' => 'Too many verification attempts. Try again later.']);
        }
        try {
            $this->passkeys->verify($data['credential'], $request->session(), 'mfa', $user);
        } catch (ValidationException $e) {
            RateLimiter::hit($throttleKey, 900);
            RateLimiter::hit($accountKey, 3600);
            $this->audit->record('auth.mfa_failed', $user, ['method' => 'passkey'], $user);
            throw $e;
        }
        RateLimiter::clear($throttleKey);
        RateLimiter::clear($accountKey);
        $request->session()->forget(self::PENDING_KEY);

        return response()->json(['redirect' => $this->complete($request, $user, 'passkey_second_step')->getTargetUrl()]);
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($user) {
            $this->audit->record('auth.logout', $user, [], $user);
        }

        return redirect()->route('home');
    }

    private function complete(Request $request, User $user, string $method): RedirectResponse
    {
        // Last line of defence: no path may sign in a system account (the automated newsroom).
        abort_if($user->is_system, 403);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.epoch', $user->session_epoch);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $this->audit->record('auth.login', $user, ['method' => $method], $user);

        return redirect()->intended(self::homeFor($user));
    }

    /**
     * Who may sign in here: newsroom staff, and people at an advertiser (the advertiser portal only; they hold no
     * newsroom permission, so EditorialAccess still keeps them out of /admin). Never a system account.
     */
    public static function maySignIn(User $user): bool
    {
        return ! $user->is_system && ($user->canAccess('newsroom.access') || $user->canAccess('shop.enter') || $user->canAccess('shop.supplier') || $user->canAccess('advertisers.portal'));
    }

    /** Where a signed-in person starts: the newsroom for staff, the advertiser portal for advertisers. */
    public static function homeFor(?User $user): string
    {
        return match (true) {
            $user === null || $user->canAccess('newsroom.access') => route('admin.dashboard'),
            $user->canAccess('shop.enter') => $user->canAccess('shop.manage') ? route('admin.shop') : route('admin.shop.orders'),
            $user->canAccess('shop.supplier') => route('admin.supply'),
            $user->canAccess('advertisers.portal') => route('advertiser.dashboard'),
            default => route('admin.dashboard'),
        };
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING_KEY);
        if (! is_array($pending) || ($pending['expires'] ?? 0) < now()->timestamp) {
            return null;
        }
        $user = User::find($pending['id'] ?? 0);

        return $user && self::maySignIn($user) && $user->hasMfa() ? $user : null;
    }
}
