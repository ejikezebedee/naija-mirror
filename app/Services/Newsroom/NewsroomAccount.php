<?php

namespace App\Services\Newsroom;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The automated newsroom's system account (role ai_desk, users.is_system). It is the byline and the recorded author
 * and approver of the stories the API publishes. It can never sign in: its password is random and unknown, and every
 * sign-in path refuses system accounts. Created by `php artisan newsroom:account`, never by a request.
 *
 * Rollback: images before this release do not know the role value "ai_desk" (their User model cannot read such a row:
 * staff screens, review and complaint notifications fail). `php artisan newsroom:before-rollback --confirm` (and the
 * newsroom migration's down()) call releaseForRollback() first; `newsroom:account` (or `--convert`) undoes it.
 */
class NewsroomAccount
{
    /** The role a released system account that was created (not converted) gets: one every earlier image knows. */
    public const RELEASED_ROLE = 'reader';

    /** The system account, if it exists (the oldest one, should there ever be two). */
    public function find(): ?User
    {
        return User::query()->where('is_system', true)->where('role', Role::AiDesk->value)->orderBy('id')->first();
    }

    /** The system account, created when missing; a system account released for a rollback is taken back into use. */
    public function ensure(): User
    {
        $existing = $this->find();
        if ($existing !== null) {
            return $existing;
        }
        // Released for a rollback: still is_system, or (after the migration was rolled back and run again, which drops
        // is_system) known by the system address.
        $released = User::query()->where('role', self::RELEASED_ROLE)
            ->where(fn ($q) => $q->where('is_system', true)->orWhere('email', (string) config('newsroom_api.account.email')))
            ->orderBy('id')->first();
        if ($released !== null) {
            $released->forceFill(['role' => Role::AiDesk->value, 'is_active' => true, 'is_system' => true])->save();

            return $released->fresh() ?? $released;
        }

        $user = User::query()->create([
            'name' => (string) config('newsroom_api.account.name'),
            'email' => (string) config('newsroom_api.account.email'),
            'password' => Str::random(64),
            'role' => Role::AiDesk->value,
            'is_active' => true,
        ]);
        $user->forceFill(['is_system' => true])->save();

        return $user->fresh() ?? $user;
    }

    /**
     * Before the code is rolled back to an image without the "ai_desk" role: no users row may keep that value.
     *
     * - an account converted from an existing user (`--convert`, audited as newsroom.account_converted with its former
     *   role) gets that role back and stops being a system account; its password stays random (the owner resets it if
     *   a person needs it); `newsroom:account --convert=<id> --confirm` makes it the system account again;
     * - a created account becomes an inactive "reader" (still is_system, so it can never sign in);
     *   `newsroom:account` takes it back into use.
     *
     * Plain database queries only (no enum casts), so the migration's down() can call it too. The API answers 503
     * no_account until the account is back.
     *
     * @param  bool  $dryRun  only report what would change
     * @return list<array{id: int, to: string, active: bool}>
     */
    public static function releaseForRollback(bool $dryRun = false): array
    {
        $changes = [];
        foreach (DB::table('users')->where('role', Role::AiDesk->value)->orderBy('id')->get(['id', 'is_active']) as $row) {
            $from = null;
            $logs = DB::table('audit_logs')->where('event', 'newsroom.account_converted')->where('subject_type', 'User')
                ->where('subject_id', $row->id)->orderByDesc('id')->pluck('context');
            foreach ($logs as $context) {
                $decoded = is_string($context) ? json_decode($context, true) : null;
                $candidate = is_array($decoded) ? ($decoded['from'] ?? null) : null;
                if (is_string($candidate) && $candidate !== Role::AiDesk->value && Role::tryFrom($candidate) !== null) {
                    $from = $candidate;
                    break;
                }
            }
            $values = $from !== null ? ['role' => $from, 'is_system' => false] : ['role' => self::RELEASED_ROLE, 'is_active' => false];
            if (! $dryRun) {
                DB::table('users')->where('id', $row->id)->update($values);
            }
            $changes[] = ['id' => (int) $row->id, 'to' => $values['role'], 'active' => $from !== null && (bool) $row->is_active];
        }

        return $changes;
    }
}
