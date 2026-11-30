<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The standard texts of the publisher pages, shipped in resources/content/pages. They are copied
 * into the editable settings only where a setting is still empty (see the 2026_12_03 migration);
 * after that the newsroom edits them in Publisher settings and every change keeps a revision.
 */
final class PublisherPages
{
    public const DEFAULTS = [
        'page.about' => 'about.md',
        'page.editorial_policy' => 'editorial-policy.md',
        'page.corrections_policy' => 'corrections-policy.md',
        'page.privacy' => 'privacy.md',
    ];

    public static function default(string $key): ?string
    {
        $file = self::DEFAULTS[$key] ?? null;
        if ($file === null) {
            return null;
        }

        $text = file_get_contents(resource_path('content/pages/'.$file));

        return $text === false ? null : str_replace("\r\n", "\n", trim($text));
    }

    /**
     * Copy the standard texts into settings that are missing or empty. Existing text is never
     * replaced. Writes directly (not through Setting::put) because nothing is being overwritten.
     *
     * @return list<string> the keys that were filled
     */
    public static function installDefaults(): array
    {
        $filled = [];
        $now = now();
        foreach (array_keys(self::DEFAULTS) as $key) {
            $current = DB::table('settings')->where('key', $key)->value('value');
            $decoded = $current === null ? null : json_decode($current, true);
            if ($decoded !== null && $decoded !== '') {
                continue;
            }
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => json_encode(self::default($key)), 'updated_by' => null, 'created_at' => $now, 'updated_at' => $now],
            );
            $filled[] = $key;
        }
        Cache::forget('settings:all');

        return $filled;
    }

    /** Undo installDefaults(): remove only texts that are still exactly the standard text. */
    public static function removeUnchangedDefaults(): void
    {
        foreach (array_keys(self::DEFAULTS) as $key) {
            $current = DB::table('settings')->where('key', $key)->value('value');
            if ($current !== null && json_decode($current, true) === self::default($key)) {
                DB::table('settings')->where('key', $key)->delete();
            }
        }
        Cache::forget('settings:all');
    }
}
