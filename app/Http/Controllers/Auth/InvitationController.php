<?php

namespace App\Http\Controllers\Auth;

use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** Staff accounts are created only by accepting a single-use, expiring invitation. */
class InvitationController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(string $token): View
    {
        $invitation = $this->usable($token);

        return view('auth.invitation', ['invitation' => $invitation, 'token' => $token]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->usable($token);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:200', 'confirmed', Password::min(14)],
        ]);

        if (User::query()->where('email', $invitation->email)->exists()) {
            abort(409, 'An account with this email already exists.');
        }

        $user = DB::transaction(function () use ($invitation, $data) {
            // Claim the invitation atomically so it cannot be used twice concurrently.
            $claimed = StaffInvitation::query()->whereKey($invitation->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['accepted_at' => now()]);
            abort_unless($claimed === 1, 410);

            return User::create([
                'name' => $data['name'],
                'email' => $invitation->email,
                'password' => $data['password'],
                'role' => $invitation->role->value,
            ]);
        });

        $this->audit->record('staff.invitation_accepted', $user, ['role' => $user->role->value, 'invitation' => $invitation->id], $user);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.epoch', $user->session_epoch);

        return redirect()->route('admin.mfa.setup')->with('message', 'Welcome. Secure your account with an authenticator app to continue.');
    }

    private function usable(string $token): StaffInvitation
    {
        $invitation = StaffInvitation::findByToken($token);
        abort_unless($invitation && $invitation->isUsable(), 410);

        return $invitation;
    }
}
