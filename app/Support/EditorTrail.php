<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Separation of duties for political records: the ids of everyone who created or changed a record
 * since its last verification are kept in `pending_editors`. None of them may verify it.
 * Works on the raw JSON column so it does not depend on each model's casts.
 */
final class EditorTrail
{
    public static function add(Model $record, int $userId): void
    {
        $editors = self::editors($record);
        $editors[] = $userId;
        $record->setAttribute('last_edited_by', $userId);
        $record->setAttribute('pending_editors', json_encode(array_values(array_unique($editors)), JSON_THROW_ON_ERROR));
    }

    /** @return list<int> */
    public static function editors(Model $record): array
    {
        $raw = $record->getAttribute('pending_editors');
        $list = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);

        return array_values(array_map('intval', is_array($list) ? $list : []));
    }

    /** Creator, last editor and everyone who edited since the last verification. */
    public static function isIneligibleVerifier(Model $record, int $userId): bool
    {
        $people = array_merge(self::editors($record), [(int) $record->getAttribute('created_by'), (int) $record->getAttribute('last_edited_by')]);

        return in_array($userId, $people, true);
    }

    public static function resetOnVerification(Model $record): void
    {
        $record->setAttribute('pending_editors', '[]');
    }
}
