<?php

namespace App\Http\Controllers\Admin;

use App\Models\Passkey;
use App\Services\AuditLogger;
use App\Services\NewsroomNotifier;
use App\Services\Security\Passkeys;
use App\Services\Security\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * A staff member's own passkeys (My account). A passkey is a complete way to sign in, so adding one needs the
 * current password AND a current authenticator code (someone with a hijacked session and the password still
 * cannot add their own), and the owner is told by email. Removing one signs out every other session.
 */
class PasskeyController
{
    public const MAX_PER_USER = 10;

    public function __construct(private readonly Passkeys $passkeys, private readonly AuditLogger $audit, private readonly Totp $totp,
        private readonly NewsroomNotifier $notifier) {}

    public function options(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:12'],
        ], ['current_password.required' => 'Enter your current password.', 'code.required' => 'Enter the 6-digit code from your authenticator app.']);
        $key = 'passkey-confirm:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['current_password' => 'Too many attempts. Try again in a few minutes.']);
        }
        if (! Hash::check($data['current_password'], $user->password)) {
            RateLimiter::hit($key, 900);
            $this->audit->record('auth.passkey_password_failed', $user, [], $user);
            throw ValidationException::withMessages(['current_password' => 'That is not your current password.']);
        }
        if (! $user->hasMfa() || ! $this->totp->verifyForUser($user, $data['code'])) {
            RateLimiter::hit($key, 900);
            $this->audit->record('auth.passkey_code_failed', $user, [], $user);
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the time on your device and try again.']);
        }
        RateLimiter::clear($key);
        if ($user->passkeys()->count() >= self::MAX_PER_USER) {
            throw ValidationException::withMessages(['current_password' => 'You have '.self::MAX_PER_USER.' passkeys. Remove one you no longer use first.']);
        }

        return response()->json(json_decode($this->passkeys->creationOptions($user, $request->session()), true));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'credential' => ['required', 'string', 'max:65536'],
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        $passkey = $this->passkeys->register($user, $data['credential'], (string) ($data['name'] ?? ''), $request->session());
        $this->audit->record('auth.passkey_added', $user, ['passkey' => $passkey->id, 'name' => $passkey->name], $user);
        $this->notifier->security($user, 'A passkey ("'.$passkey->name.'") was added to your account. If this was not you, remove it and change your password now.');

        return response()->json(['message' => 'Passkey "'.$passkey->name.'" added. You can now sign in with it.']);
    }

    public function destroy(Request $request, Passkey $passkey): RedirectResponse
    {
        $user = $request->user();
        abort_unless((int) $passkey->user_id === (int) $user->id, 404);
        $passkey->delete();
        // Sessions opened with it (on a lost device, say) end; this one continues.
        $user->forceFill(['session_epoch' => $user->session_epoch + 1])->save();
        $request->session()->regenerate();
        $request->session()->put('auth.epoch', $user->session_epoch);
        $this->audit->record('auth.passkey_removed', $user, ['passkey' => $passkey->id, 'name' => $passkey->name], $user);

        return back()->with('message', 'Passkey "'.$passkey->name.'" removed. You have been signed out on your other devices.');
    }
}
