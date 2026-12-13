<?php

namespace App\Services\Newsroom;

use App\Enums\Role;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One public profile for the newsroom's byline (audit of 2026-12-13, P1 item 5).
 *
 * Production had two accounts named "The Naija Mirror Newsroom": the editor account the old unattended runs used
 * (user 2, /authors/the-naija-mirror-newsroom) and the newsroom's system account (user 3, created later, so it got
 * /authors/the-naija-mirror-newsroom-2). Both are the same automated desk, so readers and search engines saw one desk
 * as two authors.
 *
 * merge() points every other account carrying the byline at the system account (users.profile_user_id): their
 * stories' bylines, structured data and the pages sitemap then use the system account's profile, which lists the
 * stories of both. The system account takes the plain address, and the other account takes the old "-2" address,
 * where it forwards permanently (301, one hop) to the plain one. No story is changed: who wrote each story
 * (articles.user_id) stays as recorded.
 *
 * separate() undoes it exactly (the migration's down()), using the addresses recorded in the audit log. Plain database
 * queries only (no enum casts), like NewsroomAccount::releaseForRollback(), so both can run from a migration.
 */
final class NewsroomByline
{
    public const MERGED_EVENT = 'author.profile_merged';

    public const SEPARATED_EVENT = 'author.profile_separated';

    /** @return list<array{id: int, into: int}> the accounts that now use the system account's profile */
    public static function merge(): array
    {
        $desk = DB::table('users')->where('is_system', true)->where('role', Role::AiDesk->value)->orderBy('id')->first(['id', 'slug']);
        $byline = (string) config('newsroom_api.account.name');
        if ($desk === null || $byline === '') {
            return [];
        }
        $plain = Str::slug($byline);
        $merged = [];
        $others = DB::table('users')->where('name', $byline)->where('id', '!=', $desk->id)->where('is_system', false)
            ->whereNull('profile_user_id')->orderBy('id')->get(['id', 'slug']);
        foreach ($others as $other) {
            DB::transaction(function () use ($other, $desk, $plain) {
                $deskSlug = (string) DB::table('users')->where('id', $desk->id)->value('slug');
                $swap = $other->slug === $plain && $deskSlug !== $plain;
                if ($swap) {
                    // users.slug is unique: park one address while the two change places.
                    DB::table('users')->where('id', $other->id)->update(['slug' => 'merging-'.$other->id.'-'.Str::lower(Str::random(8))]);
                    DB::table('users')->where('id', $desk->id)->update(['slug' => $plain]);
                    DB::table('users')->where('id', $other->id)->update(['slug' => $deskSlug]);
                }
                DB::table('users')->where('id', $other->id)->update(['profile_user_id' => $desk->id]);
                app(AuditLogger::class)->record(self::MERGED_EVENT, 'User #'.$other->id, [
                    'user_id' => (int) $other->id,
                    'into_user_id' => (int) $desk->id,
                    'slugs_swapped' => $swap,
                    'user_slug_before' => (string) $other->slug,
                    'into_slug_before' => $deskSlug,
                    'by' => 'migration',
                ], withIp: false);
            });
            $merged[] = ['id' => (int) $other->id, 'into' => (int) $desk->id];
        }

        return $merged;
    }

    /** Undo merge(): every account gets its own profile and its own address back. */
    public static function separate(): void
    {
        $users = DB::table('users')->whereNotNull('profile_user_id')->orderByDesc('id')->get(['id', 'slug', 'profile_user_id']);
        foreach ($users as $user) {
            DB::transaction(function () use ($user) {
                $record = DB::table('audit_logs')->where('event', self::MERGED_EVENT)->where('subject', 'User #'.$user->id)
                    ->orderByDesc('id')->value('context');
                $context = is_string($record) ? (array) json_decode($record, true) : [];
                $into = (int) $user->profile_user_id;
                $intoSlug = (string) DB::table('users')->where('id', $into)->value('slug');
                // Only put the addresses back if they are still where merge() left them.
                if (($context['slugs_swapped'] ?? false) === true && $user->slug === ($context['into_slug_before'] ?? null)
                    && $intoSlug === ($context['user_slug_before'] ?? null)) {
                    DB::table('users')->where('id', $user->id)->update(['slug' => 'separating-'.$user->id.'-'.Str::lower(Str::random(8))]);
                    DB::table('users')->where('id', $into)->update(['slug' => (string) $context['into_slug_before']]);
                    DB::table('users')->where('id', $user->id)->update(['slug' => (string) $context['user_slug_before']]);
                }
                DB::table('users')->where('id', $user->id)->update(['profile_user_id' => null]);
                app(AuditLogger::class)->record(self::SEPARATED_EVENT, 'User #'.$user->id, [
                    'user_id' => (int) $user->id,
                    'from_user_id' => $into,
                    'by' => 'migration',
                ], withIp: false);
            });
        }
    }
}
