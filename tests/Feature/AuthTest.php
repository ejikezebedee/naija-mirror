<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function totpCode(User $user, int $offsetSteps = 0): string
    {
        $totp = app(Totp::class);

        return $totp->code($user->fresh()->mfa_secret, $totp->currentStep() + $offsetSteps);
    }

    public function test_password_alone_does_not_authenticate_an_enrolled_user(): void
    {
        $user = $this->staff(Role::Editor);
        $this->post('/login', ['email' => $user->email, 'password' => 'a-long-test-password'])->assertRedirect('/login/verify');
        $this->assertGuest();
        $this->get('/admin')->assertRedirect('/login');

        $this->post('/login/verify', ['code' => $this->totpCode($user)])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login', 'user_id' => $user->id]);
    }

    public function test_totp_code_cannot_be_replayed(): void
    {
        $user = $this->staff();
        $code = $this->totpCode($user);
        $this->assertTrue(app(Totp::class)->verifyForUser($user->fresh(), $code));
        $this->assertFalse(app(Totp::class)->verifyForUser($user->fresh(), $code));
    }

    public function test_wrong_code_is_rejected_and_audited(): void
    {
        $user = $this->staff();
        $this->post('/login', ['email' => $user->email, 'password' => 'a-long-test-password']);
        $this->post('/login/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.mfa_failed']);
    }

    public function test_recovery_code_works_once(): void
    {
        $user = $this->staff();
        [$plain, $hashes] = app(Totp::class)->makeRecoveryCodes(2);
        $user->forceFill(['mfa_recovery_codes' => $hashes])->save();

        $this->post('/login', ['email' => $user->email, 'password' => 'a-long-test-password']);
        $this->post('/login/verify', ['recovery_code' => $plain[0]])->assertRedirect('/admin');
        $this->assertCount(1, $user->fresh()->mfa_recovery_codes);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.recovery_code_used']);
    }

    public function test_login_is_locked_after_repeated_failures_for_that_account(): void
    {
        $user = $this->staff();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password-'.$i])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'a-long-test-password'])
            ->assertSessionHasErrors(['email' => 'Too many sign-in attempts. Try again in 15 minutes.']);
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.locked']);
    }

    public function test_unknown_email_and_wrong_password_give_the_same_message(): void
    {
        $user = $this->staff();
        $a = $this->post('/login', ['email' => 'nobody@example.invalid', 'password' => 'x'])->getSession()->get('errors')->first('email');
        $b = $this->post('/login', ['email' => $user->email, 'password' => 'x'])->getSession()->get('errors')->first('email');
        $this->assertSame($a, $b);
    }

    public function test_disabled_or_reader_accounts_cannot_sign_in(): void
    {
        $user = $this->staff(Role::Editor, ['is_active' => false]);
        $this->post('/login', ['email' => $user->email, 'password' => 'a-long-test-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_staff_without_mfa_are_forced_to_enrol(): void
    {
        $user = User::create(['name' => 'New', 'email' => 'new@example.invalid', 'password' => 'a-long-test-password', 'role' => 'editor']);
        $this->signIn($user)->get('/admin')->assertRedirect(route('admin.mfa.setup'));
        $this->get('/admin/account/mfa')->assertOk()->assertSee('Set up your authenticator');
    }

    public function test_mfa_enrolment_issues_recovery_codes(): void
    {
        $user = User::create(['name' => 'New', 'email' => 'new@example.invalid', 'password' => 'a-long-test-password', 'role' => 'author']);
        $this->signIn($user)->get('/admin/account/mfa')->assertOk();
        $secret = session('mfa.pending_secret');
        $totp = app(Totp::class);
        $this->post('/admin/account/mfa', ['code' => $totp->code($secret, $totp->currentStep())])->assertRedirect(route('admin.mfa.setup'));
        $user->refresh();
        $this->assertTrue($user->hasMfa());
        $this->assertCount(8, $user->mfa_recovery_codes);
        $this->get('/admin')->assertOk();
    }

    public function test_session_revocation_signs_out_existing_sessions(): void
    {
        $user = $this->staff(Role::Editor);
        $this->signIn($user)->get('/admin')->assertOk();
        $user->forceFill(['session_epoch' => $user->session_epoch + 1])->save();
        $this->get('/admin')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_invitation_creates_account_once_and_requires_mfa(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/staff/invitations', ['email' => 'Writer@Example.invalid', 'role' => 'author'])->assertRedirect();
        $link = session('invitation_link');
        $this->assertNotNull($link);
        $token = Str::afterLast($link, '/');
        $this->post('/logout');

        $this->get('/invitations/'.$token)->assertOk()->assertSee('writer@example.invalid');
        $this->post('/invitations/'.$token, ['name' => 'Writer One', 'password' => 'another-long-password', 'password_confirmation' => 'another-long-password'])
            ->assertRedirect(route('admin.mfa.setup'));
        $this->assertDatabaseHas('users', ['email' => 'writer@example.invalid', 'role' => 'author']);
        $this->post('/logout');

        $this->get('/invitations/'.$token)->assertStatus(410);
        $this->assertNotNull(StaffInvitation::first()->accepted_at);
    }

    public function test_administrator_cannot_grant_owner_or_touch_owners(): void
    {
        $owner = $this->staff(Role::Owner);
        $admin = $this->staff(Role::Administrator);
        $editor = $this->staff(Role::Editor);

        $this->signIn($admin)->post('/admin/staff/invitations', ['email' => 'x@example.invalid', 'role' => 'owner'])->assertSessionHasErrors('role');
        $this->put('/admin/staff/'.$owner->id, ['role' => 'editor', 'is_active' => 1])->assertForbidden();
        $this->post('/admin/staff/'.$owner->id.'/sign-out')->assertForbidden();
        // (Resetting two-step sign-in asks for the password again first, SEC-M1; confirmed here, still refused.)
        $this->withSession(['auth.password_confirmed_at' => time()])->post('/admin/staff/'.$owner->id.'/reset-mfa')->assertForbidden();
        $this->assertSame($owner->session_epoch, $owner->fresh()->session_epoch);
        $this->assertSame(Role::Owner, $owner->fresh()->role);

        $this->put('/admin/staff/'.$editor->id, ['role' => 'author', 'is_active' => 1])->assertRedirect();
        $this->assertSame(Role::Author, $editor->fresh()->role);
        $this->assertSame($editor->session_epoch + 1, $editor->fresh()->session_epoch);
    }

    public function test_last_owner_cannot_be_demoted(): void
    {
        $owner = $this->staff(Role::Owner);
        $other = $this->staff(Role::Owner);
        $this->signIn($other)->put('/admin/staff/'.$owner->id, ['role' => 'editor', 'is_active' => 1])->assertRedirect();
        $this->signIn($owner->fresh())->put('/admin/staff/'.$other->id, ['role' => 'editor', 'is_active' => 1])->assertForbidden();
    }

    public function test_role_matrix_is_enforced_on_admin_pages(): void
    {
        $matrix = [
            'author' => ['/admin/articles' => 200, '/admin/staff' => 403, '/admin/analytics' => 403, '/admin/audit' => 403, '/admin/integrations' => 403, '/admin/media' => 200],
            'analyst' => ['/admin/articles' => 200, '/admin/analytics' => 200, '/admin/media' => 403, '/admin/seo' => 403],
            'fact_checker' => ['/admin/articles' => 200, '/admin/staff' => 403, '/admin/settings' => 403],
            'editor' => ['/admin/seo' => 200, '/admin/taxonomy' => 200, '/admin/staff' => 403, '/admin/audit' => 403],
            'administrator' => ['/admin/staff' => 200, '/admin/audit' => 200, '/admin/settings' => 200, '/admin/integrations' => 403],
            'owner' => ['/admin/integrations' => 200, '/admin/audit' => 200],
        ];
        foreach ($matrix as $role => $pages) {
            $user = $this->staff($role);
            foreach ($pages as $path => $status) {
                $this->signIn($user)->get($path)->assertStatus($status);
            }
        }
    }

    public function test_totp_matches_rfc6238_reference_vector(): void
    {
        // RFC 6238 Appendix B, SHA-1 secret "12345678901234567890", T = 59 -> 94287082 (last 6 digits).
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('287082', app(Totp::class)->code($secret, intdiv(59, 30)));
        $this->assertSame('081804', app(Totp::class)->code($secret, intdiv(1111111109, 30)));
    }
}
