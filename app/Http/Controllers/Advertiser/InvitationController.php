<?php

namespace App\Http\Controllers\Advertiser;

use App\Enums\Role;
use App\Models\AdvertiserInvitation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Advertiser-portal accounts are created only by accepting a single-use, expiring invitation from commercial staff.
 * The account gets the advertiser role (no newsroom permission) and is linked to exactly one advertiser.
 */
class InvitationController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(string $token): View
    {
        $invitation = $this->usable($token);

        return view('advertiser.invitation', ['invitation' => $invitation->load('advertiser'), 'token' => $token]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->usable($token);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:200', 'confirmed', Password::min(14)],
            'terms' => ['accepted'],
        ], ['terms.accepted' => 'Confirm that you act for this advertiser and that your adverts will be lawful, truthful and your own to use.']);

        if (User::query()->where('email', $invitation->email)->exists()) {
            abort(409, 'An account with this email already exists.');
        }

        $user = DB::transaction(function () use ($invitation, $data) {
            $claimed = AdvertiserInvitation::query()->whereKey($invitation->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['accepted_at' => now()]);
            abort_unless($claimed === 1, 410);

            $user = User::create([
                'name' => $data['name'],
                'email' => $invitation->email,
                'password' => $data['password'],
                'role' => Role::Advertiser->value,
            ]);
            DB::table('advertiser_users')->insert(['advertiser_id' => $invitation->advertiser_id, 'user_id' => $user->id,
                'added_by' => $invitation->invited_by, 'created_at' => now(), 'updated_at' => now()]);

            return $user;
        });

        $this->audit->record('ads.advertiser_invitation_accepted', $user, ['advertiser' => $invitation->advertiser_id, 'invitation' => $invitation->id], $user);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.epoch', $user->session_epoch);

        return redirect()->route('advertiser.security')->with('message', 'Welcome. Secure your account with an authenticator app to continue.');
    }

    private function usable(string $token): AdvertiserInvitation
    {
        $invitation = AdvertiserInvitation::findByToken($token);
        abort_unless($invitation !== null && $invitation->isUsable() && $invitation->advertiser->is_active, 410);

        return $invitation;
    }
}
