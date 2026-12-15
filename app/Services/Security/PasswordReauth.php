<?php

namespace App\Services\Security;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Checks the password of someone who is already signed in, before a change to how they sign in (SEC-M1, security
 * audit 2026-12; ASVS 5.0 V7.5.1). The attempts are limited per account, shared by every form that asks for it (the
 * "confirm your password" page and the password change form), so a stolen session cannot be used to guess the
 * password: 5 wrong tries, then nothing for 15 minutes, whichever browser or address they come from.
 */
class PasswordReauth
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 900;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @throws ValidationException when the password is wrong or the account has used up its attempts */
    public function verify(User $user, string $password, string $field): void
    {
        $key = self::key($user);
        // Counted before the check, so requests sent at the same moment cannot each slip under the limit; a right
        // password clears the count.
        if (RateLimiter::hit($key, self::DECAY_SECONDS) > self::MAX_ATTEMPTS) {
            $this->audit->record('auth.password_confirm_locked', $user, ['field' => $field], $user);
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            throw ValidationException::withMessages([$field => 'Too many wrong passwords. Try again in '.$minutes.' minute'.($minutes === 1 ? '' : 's').'.']);
        }
        if (! Hash::check($password, (string) $user->password)) {
            $this->audit->record('auth.password_confirm_failed', $user, ['field' => $field], $user);
            throw ValidationException::withMessages([$field => 'That is not your current password.']);
        }
        RateLimiter::clear($key);
    }

    public static function key(User $user): string
    {
        return 'password-reauth:'.$user->id;
    }
}
