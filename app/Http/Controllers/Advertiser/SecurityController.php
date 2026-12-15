<?php

namespace App\Http\Controllers\Advertiser;

use App\Services\AuditLogger;
use App\Services\NewsroomNotifier;
use App\Services\Security\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Two-step verification for advertiser accounts: the same authenticator-app enrolment and recovery codes as staff
 * (App\Http\Controllers\Admin\MfaController), shown in the portal.
 */
class SecurityController
{
    public function __construct(private readonly Totp $totp, private readonly AuditLogger $audit, private readonly NewsroomNotifier $notifier) {}

    public function show(Request $request): View
    {
        $user = $request->user();
        $secret = $request->session()->get('mfa.pending_secret');
        if (! is_string($secret) || $secret === '') {
            $secret = $this->totp->generateSecret();
            $request->session()->put('mfa.pending_secret', $secret);
        }

        return view('advertiser.security', [
            'enrolled' => $user->hasMfa(),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'qr' => $this->totp->qrSvg($this->totp->provisioningUri($user, $secret)),
            'recoveryCodes' => $request->session()->pull('mfa.recovery_codes'),
            'remainingRecovery' => count($user->mfa_recovery_codes ?? []),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        // Replacing an existing authenticator needs the password typed again first: the route's
        // RequirePasswordToReplaceMfa (SEC-M1), so a hijacked session cannot swap it.
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $secret = (string) $request->session()->get('mfa.pending_secret');
        $step = $secret !== '' ? $this->totp->match($secret, $data['code']) : null;
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'That code did not match. Make sure your device clock is set automatically.']);
        }

        [$plain, $hashes] = $this->totp->makeRecoveryCodes();
        $user = $request->user();
        $wasEnrolled = $user->hasMfa();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => now(), 'mfa_last_used_step' => $step, 'mfa_recovery_codes' => $hashes])->save();
        $request->session()->forget('mfa.pending_secret');
        $request->session()->put('mfa.recovery_codes', $plain);
        $this->audit->record($wasEnrolled ? 'mfa.replaced' : 'mfa.enrolled', $user, [], $user);
        $this->notifier->security($user, $wasEnrolled
            ? 'Your authenticator app was replaced. If this was not you, change your password now and ask an administrator to reset your two-step sign-in.'
            : 'Two-step sign-in was turned on for your account.', route('advertiser.security'));

        return redirect()->route('advertiser.security')->with('message', 'Two-step verification is on. Store your recovery codes somewhere safe now; they are shown only once.');
    }

    public function regenerate(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasMfa(), 403);
        // The password was typed again on the confirmation page (route middleware password.confirm, SEC-M1).
        [$plain, $hashes] = $this->totp->makeRecoveryCodes();
        $user->forceFill(['mfa_recovery_codes' => $hashes])->save();
        $request->session()->put('mfa.recovery_codes', $plain);
        $this->audit->record('mfa.recovery_regenerated', $user, [], $user);
        $this->notifier->security($user, 'New recovery codes were made for your account; the old ones no longer work. If this was not you, change your password now.', route('advertiser.security'));

        return redirect()->route('advertiser.security')->with('message', 'New recovery codes generated. Previous codes no longer work.');
    }
}
