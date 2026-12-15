<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Advertiser;
use App\Models\User;
use App\Notifications\NewsroomNotice;
use App\Services\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * SEC-M1 (security audit 2026-12): replacing an authenticator, renewing recovery codes and resetting someone else's
 * two-step sign-in need the password typed again first (Laravel's password.confirm, 15 minutes), the password checks
 * are limited per account, and the account holder is emailed about each change. ASVS 5.0 V7.5.1.
 */
class MfaChangeConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'a-long-test-password';

    private function confirmed(): array
    {
        return ['auth.password_confirmed_at' => time()];
    }

    private function advertiserMember(): User
    {
        $advertiser = Advertiser::create(['name' => 'Example Bank', 'contact_email' => 'bank@example.invalid']);
        $user = $this->staff(Role::Advertiser);
        DB::table('advertiser_users')->insert(['advertiser_id' => $advertiser->id, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);

        return $user;
    }

    private function codeFor(string $secret): string
    {
        $totp = app(Totp::class);

        return $totp->code($secret, $totp->currentStep());
    }

    public function test_renewing_recovery_codes_needs_the_password_typed_again(): void
    {
        Notification::fake();
        $user = $this->staff(Role::Editor);
        $user->forceFill(['mfa_recovery_codes' => ['old-hash']])->save();

        $this->signIn($user)->from('/admin/account/mfa')->post('/admin/account/mfa/recovery-codes')->assertRedirect(route('password.confirm'));
        $this->assertSame(['old-hash'], $user->fresh()->mfa_recovery_codes);

        $this->get(route('password.confirm'))->assertOk()->assertSee('Confirm your password');
        $this->post(route('password.confirm'), ['password' => self::PASSWORD])->assertRedirect('/admin/account/mfa');
        $this->post('/admin/account/mfa/recovery-codes')->assertRedirect(route('admin.mfa.setup'));
        $this->assertCount(8, $user->fresh()->mfa_recovery_codes);
        Notification::assertSentTo($user, NewsroomNotice::class, fn (NewsroomNotice $n) => $n->kind === 'security');
    }

    public function test_replacing_an_authenticator_needs_the_password_typed_again(): void
    {
        Notification::fake();
        $user = $this->staff(Role::Editor);
        $old = $user->mfa_secret;

        $this->signIn($user)->get('/admin/account/mfa')->assertRedirect(route('password.confirm'));
        $this->post('/admin/account/mfa', ['code' => '000000'])->assertRedirect(route('password.confirm'));
        $this->assertSame($old, $user->fresh()->mfa_secret);

        $this->withSession($this->confirmed())->get('/admin/account/mfa')->assertOk();
        $secret = (string) session('mfa.pending_secret');
        $this->post('/admin/account/mfa', ['code' => $this->codeFor($secret)])->assertRedirect(route('admin.mfa.setup'));
        $this->assertSame($secret, $user->fresh()->mfa_secret);
        Notification::assertSentTo($user, NewsroomNotice::class, fn (NewsroomNotice $n) => $n->kind === 'security');
    }

    public function test_first_enrolment_is_not_asked_for_the_password_again(): void
    {
        $user = User::create(['name' => 'New', 'email' => 'new@example.invalid', 'password' => self::PASSWORD, 'role' => 'author']);
        $this->signIn($user)->get('/admin/account/mfa')->assertOk();
        $secret = (string) session('mfa.pending_secret');
        $this->post('/admin/account/mfa', ['code' => $this->codeFor($secret)])->assertRedirect(route('admin.mfa.setup'));
        $this->assertTrue($user->fresh()->hasMfa());
    }

    public function test_the_confirmation_lasts_fifteen_minutes(): void
    {
        $user = $this->staff(Role::Editor);
        $this->signIn($user)->withSession($this->confirmed())->get('/admin/account/mfa')->assertOk();
        $this->travel(16)->minutes();
        $this->get('/admin/account/mfa')->assertRedirect(route('password.confirm'));
    }

    public function test_resetting_someone_elses_two_step_sign_in_needs_the_password_typed_again(): void
    {
        Notification::fake();
        $owner = $this->staff(Role::Owner);
        $editor = $this->staff(Role::Editor);

        $this->signIn($owner)->from('/admin/staff')->post('/admin/staff/'.$editor->id.'/reset-mfa')->assertRedirect(route('password.confirm'));
        $this->assertTrue($editor->fresh()->hasMfa());

        $this->withSession($this->confirmed())->post('/admin/staff/'.$editor->id.'/reset-mfa')->assertRedirect();
        $this->assertFalse($editor->fresh()->hasMfa());
        Notification::assertSentTo($editor, NewsroomNotice::class, fn (NewsroomNotice $n) => $n->kind === 'security');
    }

    public function test_a_wrong_password_is_refused_and_attempts_are_limited_per_account(): void
    {
        $user = $this->staff(Role::Editor);
        $this->signIn($user);
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('password.confirm'), ['password' => 'not-the-password'])->assertSessionHasErrors('password');
        }
        // The sixth try is refused even with the right password, so a stolen session cannot guess the password.
        $this->post(route('password.confirm'), ['password' => self::PASSWORD])->assertSessionHasErrors('password');
        $this->assertNull(session('auth.password_confirmed_at'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.password_confirm_failed']);

        // The limit belongs to the account, not to the session.
        $this->post('/logout');
        $this->signIn($user)->post(route('password.confirm'), ['password' => self::PASSWORD])->assertSessionHasErrors('password');

        $this->travel(16)->minutes();
        $this->signIn($user)->post(route('password.confirm'), ['password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->assertNotNull(session('auth.password_confirmed_at'));
    }

    public function test_the_password_change_form_shares_the_same_limit_and_sends_a_notice(): void
    {
        Notification::fake();
        $user = $this->staff(Role::Editor);
        $this->signIn($user);
        $new = ['password' => 'a-new-long-password-1', 'password_confirmation' => 'a-new-long-password-1'];
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/account/password', ['current_password' => 'wrong-password'] + $new)->assertSessionHasErrors('current_password');
        }
        $this->post('/admin/account/password', ['current_password' => self::PASSWORD] + $new)->assertSessionHasErrors('current_password');
        $this->assertTrue(password_verify(self::PASSWORD, $user->fresh()->password));
        Notification::assertNothingSent();

        $this->travel(16)->minutes();
        $this->signIn($user)->post('/admin/account/password', ['current_password' => self::PASSWORD] + $new)->assertSessionHasNoErrors();
        $this->assertTrue(password_verify('a-new-long-password-1', $user->fresh()->password));
        Notification::assertSentTo($user, NewsroomNotice::class, fn (NewsroomNotice $n) => $n->kind === 'security');
    }

    public function test_advertisers_are_asked_for_the_password_again_too(): void
    {
        Notification::fake();
        $member = $this->advertiserMember();
        $old = $member->mfa_secret;

        $this->signIn($member)->get('/advertiser/security')->assertRedirect(route('password.confirm'));
        $this->from('/advertiser/security')->post('/advertiser/security/recovery-codes')->assertRedirect(route('password.confirm'));
        $this->post('/advertiser/security', ['code' => '000000'])->assertRedirect(route('password.confirm'));
        $this->assertSame($old, $member->fresh()->mfa_secret);
        $this->assertNull($member->fresh()->mfa_recovery_codes);

        $this->get(route('password.confirm'))->assertOk();
        $this->post(route('password.confirm'), ['password' => self::PASSWORD])->assertRedirect('/advertiser/security');
        $this->post('/advertiser/security/recovery-codes')->assertRedirect(route('advertiser.security'));
        $this->assertCount(8, $member->fresh()->mfa_recovery_codes);
        Notification::assertSentTo($member, NewsroomNotice::class, fn (NewsroomNotice $n) => $n->kind === 'security' && str_contains($n->url, '/advertiser/security'));

        // The email speaks to anyone (an advertiser has no newsroom) and does not offer an opt-out it cannot honour.
        $mail = (new NewsroomNotice('security', 'Your recovery codes were renewed.', route('advertiser.security')))->toMail($member);
        $text = strtolower($mail->subject.' '.implode(' ', $mail->introLines).' '.$mail->actionText.' '.implode(' ', $mail->outroLines));
        $this->assertStringNotContainsString('newsroom', $text);
        $this->assertStringNotContainsString('switch these emails off', $text);
        $this->assertStringContainsString('your recovery codes were renewed.', $text);
    }

    public function test_the_confirmation_page_needs_a_signed_in_account(): void
    {
        $this->get(route('password.confirm'))->assertRedirect(route('login'));
        $this->post(route('password.confirm'), ['password' => 'x'])->assertRedirect(route('login'));
    }
}
