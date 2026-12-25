<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Models\StaffGrant;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NewsroomNotifier;
use App\Support\Tables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Staff administration. Administrators manage non-owner staff; only owners can grant or
 * change owner/administrator roles. The last active owner cannot be demoted or disabled.
 */
class StaffController
{
    public function __construct(private readonly AuditLogger $audit, private readonly NewsroomNotifier $notifier) {}

    public function index(Request $request): View
    {
        Gate::authorize('staff.manage');

        return view('admin.staff.index', [
            // Advertiser-portal accounts are managed on the advertising screen, not here.
            'staff' => User::query()->where('is_system', false)->where('role', '!=', Role::Advertiser->value)->orderByRaw("CASE WHEN role = 'reader' THEN 1 ELSE 0 END")->orderBy('name')->get()
                ->when(Tables::ready('staff_grants'), fn ($staff) => $staff->load(['grants' => fn ($q) => $q->current()])),
            'invitations' => StaffInvitation::query()->with('inviter')->whereNull('accepted_at')->latest()->limit(50)->get(),
            'assignable' => Role::assignableBy($request->user()->role),
            'newLink' => $request->session()->pull('invitation_link'),
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        Gate::authorize('staff.manage');
        $actor = $request->user();
        $assignable = array_map(fn (Role $r) => $r->value, Role::assignableBy($actor->role));

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(array_diff($assignable, [Role::Reader->value]))],
        ]);
        $email = mb_strtolower(trim($data['email']));

        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'A staff account with this email already exists.']);
        }

        // Only one live invitation per address.
        StaffInvitation::query()->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $token = Str::random(64);
        $invitation = StaffInvitation::create([
            'email' => $email,
            'role' => $data['role'],
            'token_hash' => hash('sha256', $token),
            'invited_by' => $actor->id,
            'expires_at' => now()->addHours(config('newsroom.invitation_hours')),
        ]);
        $this->audit->record('staff.invited', $invitation, ['role' => $data['role']]);

        // No email provider is active yet: the link is shown once for the inviter to deliver securely.
        $request->session()->put('invitation_link', route('invitations.show', $token));

        return back()->with('message', 'Invitation created. Copy the link below and send it to the new colleague through a trusted channel. It is shown only once.');
    }

    public function revokeInvitation(Request $request, StaffInvitation $invitation): RedirectResponse
    {
        Gate::authorize('staff.manage');
        abort_unless(in_array($invitation->role, Role::assignableBy($request->user()->role), true), 403);
        $invitation->update(['revoked_at' => now()]);
        $this->audit->record('staff.invitation_revoked', $invitation);

        return back()->with('message', 'Invitation revoked.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('staff.manage');
        $actor = $request->user();
        $assignable = array_map(fn (Role $r) => $r->value, Role::assignableBy($actor->role));

        $data = $request->validate([
            'role' => ['required', Rule::in($assignable)],
            'is_active' => ['required', 'boolean'],
        ]);

        // Administrators cannot modify owners or other administrators.
        if (! in_array($user->role->value, $assignable, true)) {
            abort(403, 'You cannot change this account.');
        }
        if ($user->is($actor) && ($data['role'] !== $actor->role->value || ! $data['is_active'])) {
            throw ValidationException::withMessages(['role' => 'You cannot change your own role or disable your own account.']);
        }
        if ($user->role === Role::Owner && ($data['role'] !== Role::Owner->value || ! $data['is_active'])
            && User::query()->where('role', Role::Owner->value)->where('is_active', true)->count() <= 1) {
            throw ValidationException::withMessages(['role' => 'The last active owner cannot be demoted or disabled.']);
        }

        $before = ['role' => $user->role->value, 'active' => $user->is_active];
        $changed = $before['role'] !== $data['role'] || $before['active'] !== (bool) $data['is_active'];
        $user->forceFill([
            'role' => $data['role'],
            'is_active' => (bool) $data['is_active'],
            // Any change of privilege ends that person's current sessions.
            'session_epoch' => $changed ? $user->session_epoch + 1 : $user->session_epoch,
        ])->save();

        // Rights given on top of a role were given for that work: they do not come back with a new role or a reopened account.
        if ($changed && Tables::ready('staff_grants')) {
            $user->grants()->delete();
        }
        if ($changed && Tables::ready('supplier_users')) {
            \Illuminate\Support\Facades\DB::table('supplier_users')->where('user_id', $user->id)->delete();
        }
        if ($changed) {
            $this->audit->record($data['is_active'] ? 'staff.role_changed' : 'staff.deactivated', $user, [
                'from' => $before['role'], 'to' => $data['role'], 'active' => (bool) $data['is_active'],
            ]);
        }

        return back()->with('message', 'Access updated for '.$user->name.'.');
    }

    /** One right on top of the role, for good or until the end of a day. Nobody gives a right they do not hold. */
    public function grant(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('staff.manage');
        $this->assertCanManage($request->user(), $user);
        abort_unless($user->role->isStaff() && Tables::ready('staff_grants'), 403);
        $data = $request->validate([
            'ability' => ['required', 'string', Rule::in(array_keys(Role::GRANTABLE))],
            'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'before:+2 years'],
        ]);
        abort_unless($request->user()->canAccess($data['ability']), 403);
        if ($user->role->can($data['ability'])) {
            return back()->with('message', $user->name.' can do this already.');
        }
        $grant = StaffGrant::query()->updateOrCreate(['user_id' => $user->id, 'ability' => $data['ability']],
            ['until' => isset($data['until']) ? \Illuminate\Support\Carbon::parse($data['until'])->endOfDay() : null, 'granted_by' => $request->user()->id]);
        // The rights about orders do nothing for someone who cannot open the orders.
        if (in_array($grant->ability, Role::ABOUT_ORDERS, true) && ! $user->role->can('shop.orders')) {
            $orders = StaffGrant::query()->firstOrNew(['user_id' => $user->id, 'ability' => 'shop.orders']);
            if (! $orders->exists || ($orders->until !== null && ($grant->until === null || $grant->until->gt($orders->until)))) {
                $orders->fill(['until' => $grant->until, 'granted_by' => $request->user()->id])->save();
            }
        }
        $this->audit->record('staff.right_given', $user, ['right' => $grant->ability, 'until' => $grant->until?->toDateString()]);

        return back()->with('message', $user->name.' can now: '.$grant->label().'.');
    }

    public function takeBack(Request $request, User $user, int $grant): RedirectResponse
    {
        Gate::authorize('staff.manage');
        $this->assertCanManage($request->user(), $user);
        $given = $user->grants()->findOrFail($grant);
        $given->delete();
        if ($given->ability === 'shop.orders') {
            $user->grants()->whereIn('ability', Role::ABOUT_ORDERS)->delete();
        }
        $this->audit->record('staff.right_taken_back', $user, ['right' => $given->ability]);

        return back()->with('message', 'Taken back from '.$user->name.'.');
    }

    public function revokeSessions(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('staff.manage');
        $this->assertCanManage($request->user(), $user);
        $user->forceFill(['session_epoch' => $user->session_epoch + 1])->save();
        $this->audit->record('staff.sessions_revoked', $user, ['by' => 'administrator']);

        return back()->with('message', $user->name.' has been signed out everywhere.');
    }

    public function resetMfa(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('staff.manage');
        $this->assertCanManage($request->user(), $user);

        $user->forceFill([
            'mfa_secret' => null, 'mfa_confirmed_at' => null, 'mfa_last_used_step' => null, 'mfa_recovery_codes' => null,
            'session_epoch' => $user->session_epoch + 1,
        ])->save();
        // A reset is for a lost or stolen device: their passkeys go too.
        $removed = $user->passkeys()->delete();
        $this->audit->record('mfa.reset', $user, ['passkeys_removed' => $removed]);
        $this->notifier->security($user, 'An administrator reset your two-step sign-in. You will set up your authenticator again at your next sign-in. If you did not ask for this, tell the editor in charge.');

        return back()->with('message', 'Two-step verification reset for '.$user->name.($removed ? ' and '.$removed.' passkey(s) removed' : '').'. They must enrol again at next sign-in.');
    }

    /** Actors may only act on accounts whose role they could assign (never owners for administrators), and not on themselves. */
    private function assertCanManage(User $actor, User $target): void
    {
        $assignable = array_map(fn (Role $r) => $r->value, Role::assignableBy($actor->role));
        abort_unless(in_array($target->role->value, $assignable, true) && ! $target->is($actor), 403);
    }
}
