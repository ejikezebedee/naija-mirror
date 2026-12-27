<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The sentence about backups on the live privacy page says what is done today; the owner approved the words on 2026-12-26.
 * Only that sentence is replaced, and only where it still stands as it was. Setting::put keeps the text before as a revision.
 */
return new class extends Migration
{
    private const EARLIER = 'Our database is backed up every night and each backup is kept for 14 days, so information we delete can remain in a backup for up to 14 days.';

    private const NOW = 'We make a locked copy of the website every day, and our hosting company makes one every week. Copies are normally deleted after about two weeks, so information we delete can remain in a copy until then.';

    public function up(): void
    {
        $this->swap(self::EARLIER, self::NOW);
    }

    public function down(): void
    {
        $this->swap(self::NOW, self::EARLIER);
    }

    private function swap(string $from, string $to): void
    {
        $text = Schema::hasTable('settings') ? Setting::query()->find('page.privacy')?->value : null;
        if (is_string($text) && substr_count($text, $from) === 1) {
            Setting::put('page.privacy', str_replace($from, $to, $text));
        }
    }
};
