<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Passkey;
use App\Models\User;
use App\Notifications\NewsroomNotice;
use App\Services\Security\Passkeys;
use App\Services\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\SoftAuthenticator;
use Tests\TestCase;

/**
 * Passkeys (Stage 3D). A software authenticator (tests/Support/SoftAuthenticator) makes real keys and signatures,
 * so web-auth/webauthn-lib's full verification runs on every request here; nothing in the library is mocked.
 */
class PasskeysTest extends TestCase
{
    use RefreshDatabase;

    private function authenticator(): SoftAuthenticator
    {
        $passkeys = app(Passkeys::class);

        return new SoftAuthenticator($passkeys->origin(), $passkeys->rpId());
    }

    /** The password and a fresh authenticator code (the replay guard is reset, as each code works once). */
    private function confirm(User $user): array
    {
        $user->refresh()->forceFill(['mfa_last_used_step' => null])->save();
        $totp = app(Totp::class);

        return ['current_password' => 'a-long-test-password', 'code' => $totp->code((string) $user->mfa_secret, $totp->currentStep())];
    }

    private function enrol(User $user, SoftAuthenticator $device, string $name = 'My phone'): Passkey
    {
        $options = $this->signIn($user)->postJson('/admin/account/passkeys/options', $this->confirm($user))->assertOk()->json();
        $this->signIn($user)->postJson('/admin/account/passkeys', ['credential' => $device->create($options), 'name' => $name])
            ->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'added'));

        return Passkey::query()->latest('id')->firstOrFail();
    }

    private function signOut(): void
    {
        $this->post('/logout');
        $this->assertGuest();
    }

    public function test_add_a_passkey_and_sign_in_with_it_without_a_password(): void
    {
        $editor = $this->staff(Role::Editor);
        $device = $this->authenticator();
        Notification::fake();
        $options = $this->signIn($editor)->postJson('/admin/account/passkeys/options', $this->confirm($editor))->assertOk()->json();
        $this->assertSame('localhost', $options['rp']['id']);
        $this->assertSame('required', $options['authenticatorSelection']['userVerification']);
        $this->assertSame('required', $options['authenticatorSelection']['residentKey']);
        $this->assertSame('none', $options['attestation']);
        // The WebAuthn user handle is the stored 48-character random value, not the account id or email.
        $handle = \ParagonIE\ConstantTime\Base64UrlSafe::decodeNoPadding($options['user']['id']);
        $this->assertSame($editor->fresh()->webauthn_handle, $handle);
        $this->assertSame(48, strlen($handle));
        $this->assertNotContains($handle, [(string) $editor->id, $editor->email]);

        $this->signIn($editor)->postJson('/admin/account/passkeys', ['credential' => $device->create($options), 'name' => 'Work laptop'])->assertOk();
        $passkey = Passkey::query()->firstOrFail();
        $this->assertSame('Work laptop', $passkey->name);
        $this->assertSame($editor->id, $passkey->user_id);
        $this->signIn($editor)->get('/admin/account')->assertOk()->assertSee('Work laptop');
        // The owner is told, by email even if they turned newsroom emails off.
        Notification::assertSentTo($editor, NewsroomNotice::class, fn (NewsroomNotice $n) => $n->kind === 'security'
            && str_contains($n->title, 'Work laptop') && in_array('mail', $n->via($editor->fresh()->forceFill(['notify_by_email' => false])), true));

        $this->signOut();
        $login = $this->postJson('/login/passkey/options')->assertOk()->json();
        $this->assertSame([], $login['allowCredentials'] ?? [], 'any of this site\'s passkeys may answer');
        $this->postJson('/login/passkey', ['credential' => $device->get($login)])->assertOk()->assertJsonPath('redirect', route('admin.dashboard'));
        $this->assertAuthenticatedAs($editor);
        $this->assertSame($editor->session_epoch, session('auth.epoch'));
        $this->assertNotNull($passkey->fresh()->last_used_at);
        $this->assertSame('passkey', AuditLog::query()->where('event', 'auth.login')->latest('id')->first()->context['method']);
        $this->assertTrue(AuditLog::query()->where('event', 'auth.passkey_added')->exists());
    }

    public function test_adding_a_passkey_needs_the_password_and_an_authenticator_code(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->postJson('/admin/account/passkeys/options', ['current_password' => 'wrong'] + $this->confirm($editor))->assertStatus(422)->assertJsonValidationErrors('current_password');
        // A hijacked session plus the password is not enough.
        $this->signIn($editor)->postJson('/admin/account/passkeys/options', ['current_password' => 'a-long-test-password'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->signIn($editor)->postJson('/admin/account/passkeys/options', ['current_password' => 'a-long-test-password', 'code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertTrue(\App\Models\AuditLog::query()->where('event', 'auth.passkey_code_failed')->exists());
        // Without fresh options the browser's answer is refused.
        $device = $this->authenticator();
        $stale = ['user' => ['id' => 'AAAA'], 'challenge' => 'AAAA'];
        $this->signIn($editor)->postJson('/admin/account/passkeys', ['credential' => $device->create($stale)])->assertStatus(422)->assertJsonValidationErrors('passkey');
        $this->assertSame(0, Passkey::query()->count());
    }

    public function test_forged_and_replayed_answers_are_refused(): void
    {
        // The sign-in routes' general throttle is lifted so each check below is reached (the passkey limiter stays).
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $editor = $this->staff(Role::Editor);
        $device = $this->authenticator();
        $this->enrol($editor, $device);
        $this->signOut();

        // Another website (phishing page) cannot use the answer.
        $options = $this->postJson('/login/passkey/options')->json();
        $this->postJson('/login/passkey', ['credential' => $device->get($options, origin: 'https://thenaijamirror.com.evil.example')])->assertStatus(422);
        // Without fingerprint, face or PIN (user verification) the passkey is only one factor.
        $options = $this->postJson('/login/passkey/options')->json();
        $this->postJson('/login/passkey', ['credential' => $device->get($options, userVerified: false)])->assertStatus(422);
        // A challenge is used once.
        $options = $this->postJson('/login/passkey/options')->json();
        $answer = $device->get($options);
        $this->postJson('/login/passkey', ['credential' => $answer])->assertOk();
        $this->signOut();
        $this->postJson('/login/passkey', ['credential' => $answer])->assertStatus(422)->assertJsonPath('errors.passkey.0', fn ($m) => str_contains($m, 'expired'));
        // A signature counter that goes backwards means a cloned key.
        $options = $this->postJson('/login/passkey/options')->json();
        $this->postJson('/login/passkey', ['credential' => $device->get($options, counter: 1)])->assertStatus(422);
        // An unknown passkey.
        $stranger = $this->authenticator();
        $stranger->create(['user' => ['id' => 'AAAA'], 'challenge' => 'AAAA']);
        $options = $this->postJson('/login/passkey/options')->json();
        $this->postJson('/login/passkey', ['credential' => $stranger->get($options)])->assertStatus(422)
            ->assertJsonPath('errors.passkey.0', 'The passkey could not be verified. Try again.');
        $this->assertGuest();
        $this->assertGreaterThanOrEqual(4, AuditLog::query()->where('event', 'auth.failed')->count());
    }

    public function test_a_deactivated_account_cannot_sign_in_with_its_passkey(): void
    {
        $editor = $this->staff(Role::Editor);
        $device = $this->authenticator();
        $this->enrol($editor, $device);
        $this->signOut();
        $editor->forceFill(['is_active' => false])->save();

        $options = $this->postJson('/login/passkey/options')->json();
        $this->postJson('/login/passkey', ['credential' => $device->get($options)])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_a_passkey_can_be_the_second_step_after_the_password(): void
    {
        $editor = $this->staff(Role::Editor);
        $other = $this->staff(Role::Author);
        $device = $this->authenticator();
        $othersDevice = $this->authenticator();
        $passkey = $this->enrol($editor, $device);
        $this->enrol($other, $othersDevice);
        $this->signOut();

        $this->post('/login', ['email' => $editor->email, 'password' => 'a-long-test-password'])->assertRedirect(route('login.mfa'));
        $this->get('/login/verify')->assertOk()->assertSee('Use my passkey');
        $options = $this->postJson('/login/verify/passkey/options')->assertOk()->json();
        $this->assertSame([$device->id()], array_column($options['allowCredentials'], 'id'), 'only this person\'s passkeys');

        // Someone else's passkey does not complete this person's sign-in.
        $this->postJson('/login/verify/passkey', ['credential' => $othersDevice->get($options)])->assertStatus(422);
        $this->assertGuest();

        $options = $this->postJson('/login/verify/passkey/options')->json();
        $this->postJson('/login/verify/passkey', ['credential' => $device->get($options)])->assertOk();
        $this->assertAuthenticatedAs($editor);
        $this->assertSame('passkey_second_step', AuditLog::query()->where('event', 'auth.login')->latest('id')->first()->context['method']);
        $this->assertNotNull($passkey->fresh()->last_used_at);

        // Without a pending password step there is nothing to verify.
        $this->signOut();
        $this->postJson('/login/verify/passkey/options')->assertStatus(419);
    }

    public function test_removing_passkeys_and_administrator_reset(): void
    {
        $editor = $this->staff(Role::Editor);
        $admin = $this->staff(Role::Administrator);
        $device = $this->authenticator();
        $passkey = $this->enrol($editor, $device);

        // Registering the same authenticator twice is refused.
        $options = $this->signIn($editor)->postJson('/admin/account/passkeys/options', $this->confirm($editor))->json();
        $this->assertSame([$device->id()], array_column($options['excludeCredentials'], 'id'));
        $this->signIn($editor)->postJson('/admin/account/passkeys', ['credential' => $device->create($options)])->assertStatus(422);

        $this->signIn($admin)->delete('/admin/account/passkeys/'.$passkey->id)->assertNotFound();
        $epoch = $editor->fresh()->session_epoch;
        $this->signIn($editor)->delete('/admin/account/passkeys/'.$passkey->id)->assertRedirect();
        $this->assertSame(0, Passkey::query()->count());
        $this->assertSame($epoch + 1, $editor->fresh()->session_epoch, 'other sessions (perhaps opened with it) end');
        $this->assertSame($epoch + 1, session('auth.epoch'), 'this session continues');
        $this->assertTrue(AuditLog::query()->where('event', 'auth.passkey_removed')->exists());

        // An administrator's two-step reset (lost device) removes the person's passkeys too.
        $second = $this->enrol($editor, $this->authenticator(), 'Phone');
        // (After typing the password again, SEC-M1.)
        $this->signIn($admin)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/staff/'.$editor->id.'/reset-mfa')->assertRedirect();
        $this->assertNull($second->fresh());
        $this->assertEquals(1, AuditLog::query()->where('event', 'mfa.reset')->latest('id')->first()->context['passkeys_removed']);

        // "Sign out on every device" can remove every passkey too (after enrolling an authenticator app again).
        $editor->refresh()->forceFill(['mfa_secret' => app(Totp::class)->generateSecret(), 'mfa_confirmed_at' => now()])->save();
        $this->enrol($editor, $this->authenticator(), 'Tablet');
        $this->signIn($editor)->post('/admin/account/sign-out-everywhere', ['remove_passkeys' => 1])->assertRedirect(route('login'));
        $this->assertSame(0, $editor->passkeys()->count());
    }
}
