<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Models\Advertiser;
use App\Models\AdvertiserInvitation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Advertiser-portal accounts, managed by commercial staff: invite a person at an advertiser (single-use link shown
 * once, as for staff invitations: no email is sent), revoke an invitation, and remove a person's access (their
 * account is switched off and signed out everywhere).
 */
class AdvertiserAccountController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function invite(Request $request, Advertiser $advertiser): RedirectResponse
    {
        Gate::authorize('ads.manage');
        if (! $advertiser->is_active) {
            throw ValidationException::withMessages(['email' => 'Switch the advertiser on before inviting its people.']);
        }
        $email = mb_strtolower(trim($request->validate(['email' => ['required', 'email', 'max:190']])['email']));
        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'An account with this email already exists. Use a different address for the advertiser portal.']);
        }
        // Only one live invitation per address.
        AdvertiserInvitation::query()->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        [$invitation, $token] = AdvertiserInvitation::issue($advertiser, $email, $request->user());
        $this->audit->record('ads.advertiser_invited', $invitation, ['advertiser' => $advertiser->id], $request->user());
        $request->session()->put('advertiser_invitation_link', route('advertiser.invitations.show', $token));

        return back()->with('message', 'Invitation created for '.$advertiser->name.'. Copy the link below and send it to the person through a trusted channel. It is shown only once and works for '.AdvertiserInvitation::VALID_DAYS.' days.');
    }

    public function revoke(Request $request, AdvertiserInvitation $invitation): RedirectResponse
    {
        Gate::authorize('ads.manage');
        $invitation->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('ads.advertiser_invitation_revoked', $invitation, [], $request->user());

        return back()->with('message', 'Invitation revoked.');
    }

    public function remove(Request $request, Advertiser $advertiser, User $user): RedirectResponse
    {
        Gate::authorize('ads.manage');
        abort_unless($user->role === Role::Advertiser
            && DB::table('advertiser_users')->where('advertiser_id', $advertiser->id)->where('user_id', $user->id)->exists(), 404);
        // Switched off and signed out everywhere (EnsureSessionIsCurrent compares the epoch). The link row stays,
        // so history (who booked what) still reads correctly.
        $user->forceFill(['is_active' => false, 'session_epoch' => $user->session_epoch + 1])->save();
        $this->audit->record('ads.advertiser_access_removed', $user, ['advertiser' => $advertiser->id], $request->user());

        return back()->with('message', $user->name.' can no longer sign in to the advertiser portal.');
    }

    /** Gives removed portal access back (same account, password and two-step sign-in); sessions ended at removal stay ended. */
    public function restore(Request $request, Advertiser $advertiser, User $user): RedirectResponse
    {
        Gate::authorize('ads.manage');
        abort_unless($user->role === Role::Advertiser
            && DB::table('advertiser_users')->where('advertiser_id', $advertiser->id)->where('user_id', $user->id)->exists(), 404);
        if (! $advertiser->is_active) {
            throw ValidationException::withMessages(['advertiser' => 'Make the advertiser active first.']);
        }
        $user->forceFill(['is_active' => true])->save();
        $this->audit->record('ads.advertiser_access_restored', $user, ['advertiser' => $advertiser->id], $request->user());

        return back()->with('message', $user->name.' can sign in to the advertiser portal again.');
    }
}
