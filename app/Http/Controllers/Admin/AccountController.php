<?php

namespace App\Http\Controllers\Admin;

use App\Services\AuditLogger;
use App\Services\NewsroomNotifier;
use App\Services\Security\PasswordReauth;
use App\Services\Newsroom\ProfileLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** A staff member's own byline profile, password and sessions. */
class AccountController
{
    public function __construct(private readonly AuditLogger $audit, private readonly PasswordReauth $reauth, private readonly NewsroomNotifier $notifier) {}

    public function edit(Request $request): View
    {
        return view('admin.account.edit', ['user' => $request->user()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'public_email' => ['nullable', 'email', 'max:255'],
            'links' => ['nullable', 'array', 'max:5'],
            'links.*.label' => ['nullable', 'string', 'max:40'],
            'links.*.url' => ['nullable', 'url:https', 'max:300'],
            'notify_by_email' => ['nullable', 'boolean'],
        ]);

        $links = collect($data['links'] ?? [])
            ->filter(fn ($link) => filled($link['url'] ?? null))
            ->map(fn ($link) => ['label' => trim((string) ($link['label'] ?? '')) ?: parse_url($link['url'], PHP_URL_HOST), 'url' => $link['url']]);

        // A profile link is shown to readers as a link: never to a movement's website or the page of a source a story
        // shows unlinked (MV-10; ProfileLinks, checked again on the author page).
        $site = ProfileLinks::site();
        foreach ($links as $index => $link) {
            $problem = ProfileLinks::problem((string) $link['url'], (string) $link['label'], $site);
            if ($problem !== null && $problem['field'] === 'label') {
                throw ValidationException::withMessages(["links.$index.label" => 'This name is shown to readers on your profile, but '.$problem['why'].'. Leave the address out of the name.']);
            }
            if ($problem !== null) {
                throw ValidationException::withMessages(["links.$index.url" => 'This link is shown to readers on your profile, but '.$problem['why'].'. We never link to it: leave it out.']);
            }
        }
        $links = $links->values()->all();

        $user = $request->user();
        $user->fill([
            'name' => $data['name'],
            'job_title' => $data['job_title'] ?? null,
            'bio' => $data['bio'] ?? null,
            'public_email' => $data['public_email'] ?? null,
            'profile_links' => $links,
        ]);
        $user->notify_by_email = $request->boolean('notify_by_email');
        $user->save();
        $this->audit->record('account.profile_updated', $user);

        return back()->with('message', 'Profile saved.');
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'max:200', 'confirmed', Password::min(14)],
        ]);

        $user = $request->user();
        // Limited per account, shared with the "confirm your password" page (SEC-M1).
        $this->reauth->verify($user, $data['current_password'], 'current_password');
        // Changing the password ends every other session.
        $user->forceFill(['password' => $data['password'], 'session_epoch' => $user->session_epoch + 1])->save();
        $request->session()->regenerate();
        $request->session()->put('auth.epoch', $user->session_epoch);
        $this->audit->record('account.password_changed', $user);
        $this->notifier->security($user, 'Your password was changed and your other sessions were signed out. If this was not you, reset your password now.');

        return back()->with('message', 'Password changed. Other sessions have been signed out.');
    }

    public function revokeSessions(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user->forceFill(['session_epoch' => $user->session_epoch + 1])->save();
        $removed = $request->boolean('remove_passkeys') ? $user->passkeys()->delete() : 0;
        $this->audit->record('staff.sessions_revoked', $user, ['by' => 'self', 'passkeys_removed' => $removed]);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('message', 'You have been signed out on every device.');
    }
}
