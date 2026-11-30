<?php

namespace App\Http\Controllers\Admin;

use App\Services\AuditLogger;
use App\Services\Security\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MfaController
{
    public function __construct(private readonly Totp $totp, private readonly AuditLogger $audit) {}

    /** Enrolment: a pending secret is kept in the session until a valid code confirms it. */
    public function setup(Request $request): View
    {
        $user = $request->user();
        $secret = $request->session()->get('mfa.pending_secret');
        if (! is_string($secret) || $secret === '') {
            $secret = $this->totp->generateSecret();
            $request->session()->put('mfa.pending_secret', $secret);
        }
        $uri = $this->totp->provisioningUri($user, $secret);

        return view('admin.account.mfa', [
            'enrolled' => $user->hasMfa(),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'qr' => $this->totp->qrSvg($uri),
            'recoveryCodes' => $request->session()->pull('mfa.recovery_codes'),
            'remainingRecovery' => count($user->mfa_recovery_codes ?? []),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $rules = ['code' => ['required', 'string', 'max:12']];
        if ($request->user()->hasMfa()) {
            // Replacing an existing authenticator needs the password, so a hijacked session cannot swap it.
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
        $user->forceFill([
            'mfa_secret' => $secret,
            'mfa_confirmed_at' => now(),
            'mfa_last_used_step' => $step,
            'mfa_recovery_codes' => $hashes,
        ])->save();

        $request->session()->forget('mfa.pending_secret');
        $request->session()->put('mfa.recovery_codes', $plain);
        $this->audit->record($wasEnrolled ? 'mfa.replaced' : 'mfa.enrolled', $user);

        return redirect()->route('admin.mfa.setup')->with('message', 'Two-step verification is on. Store your recovery codes somewhere safe now; they are shown only once.');
    }

    public function regenerate(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasMfa(), 403);
        $request->validate(['password' => ['required', 'current_password']]);

        [$plain, $hashes] = $this->totp->makeRecoveryCodes();
        $user->forceFill(['mfa_recovery_codes' => $hashes])->save();
        $request->session()->put('mfa.recovery_codes', $plain);
        $this->audit->record('mfa.recovery_regenerated', $user);

        return redirect()->route('admin.mfa.setup')->with('message', 'New recovery codes generated. Previous codes no longer work.');
    }
}
