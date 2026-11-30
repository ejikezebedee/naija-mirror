<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Separation of duties for political records: everyone who created or changed a record since its
 * last verification is recorded in `political_record_editors` (one row per record and user, insert
 * only, so concurrent edits cannot lose anyone). None of them may verify it. Callers hold a row lock
 * on the record (see Entities::find(..., lock: true)) so edits and verification are serialised.
 */
final class EditorTrail
{
    /** Call after the record is saved. Persists the editor row and `last_edited_by` itself. */
    public static function add(Model $record, int $userId): void
    {
        DB::table('political_record_editors')->insertOrIgnore([
            'editable_type' => $record->getMorphClass(),
            'editable_id' => $record->getKey(),
            'user_id' => $userId,
            'created_at' => now(),
        ]);
        $record->newQuery()->whereKey($record->getKey())->update(['last_edited_by' => $userId]);
        $record->setAttribute('last_edited_by', $userId);
        $record->syncOriginalAttribute('last_edited_by');
    }

    /** @return list<int> */
    public static function editors(Model $record): array
    {
        return DB::table('political_record_editors')
            ->where('editable_type', $record->getMorphClass())->where('editable_id', $record->getKey())
            ->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Creator, last editor and everyone who edited since the last verification. */
    public static function isIneligibleVerifier(Model $record, int $userId): bool
    {
        return in_array($userId, [(int) $record->getAttribute('created_by'), (int) $record->getAttribute('last_edited_by')], true)
            || in_array($userId, self::editors($record), true);
    }

    public static function resetOnVerification(Model $record): void
    {
        DB::table('political_record_editors')
            ->where('editable_type', $record->getMorphClass())->where('editable_id', $record->getKey())
            ->delete();
    }
}
