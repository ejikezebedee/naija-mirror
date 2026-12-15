<?php

namespace App\Http\Controllers\Advertiser;

use App\Services\AuditLogger;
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
    public function __construct(private readonly Totp $totp, private readonly AuditLogger $audit) {}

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
        $rules = ['code' => ['required', 'string', 'max:12']];
        if ($request->user()->hasMfa()) {
            // Replacing an authenticator needs the password, so a hijacked session cannot swap it.
            $rules['current_password'] = ['required', 'current_password'];
        }
        $data = $request->validate($rules);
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

        return redirect()->route('advertiser.security')->with('message', 'Two-step verification is on. Store your recovery codes somewhere safe now; they are shown only once.');
    }

    public function regenerate(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasMfa(), 403);
        $request->validate(['password' => ['required', 'current_password']]);
        [$plain, $hashes] = $this->totp->makeRecoveryCodes();
        $user->forceFill(['mfa_recovery_codes' => $hashes])->save();
        $request->session()->put('mfa.recovery_codes', $plain);
        $this->audit->record('mfa.recovery_regenerated', $user, [], $user);

        return redirect()->route('advertiser.security')->with('message', 'New recovery codes generated. Previous codes no longer work.');
    }
}
