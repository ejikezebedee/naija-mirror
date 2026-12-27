<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\SettingRevision;
use App\Support\PublisherPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The sentence about backups on the privacy page, as the owner approved it on 2026-12-26: only that sentence changes. */
class PrivacyBackupSentenceTest extends TestCase
{
    use RefreshDatabase;

    private const EARLIER = 'Our database is backed up every night and each backup is kept for 14 days, so information we delete can remain in a backup for up to 14 days.';

    private const NOW = 'We make a locked copy of the website every day, and our hosting company makes one every week. Copies are normally deleted after about two weeks, so information we delete can remain in a copy until then.';

    private function migration(): object
    {
        return require database_path('migrations/2026_12_30_0502_privacy_backup_sentence.php');
    }

    private function live(): ?string
    {
        return Setting::query()->find('page.privacy')?->value;
    }

    public function test_only_the_sentence_changes_and_the_old_text_is_kept(): void
    {
        $now = PublisherPages::default('page.privacy');
        $this->assertSame(1, substr_count($now, self::NOW));
        $this->assertStringNotContainsString('every night', $now);
        $earlier = str_replace(self::NOW, self::EARLIER, $now);
        Setting::put('page.privacy', $earlier);

        $this->migration()->up();
        $this->assertSame($now, $this->live());
        $this->assertSame($earlier, SettingRevision::query()->where('key', 'page.privacy')->latest('id')->first()->value);
        $this->get('/privacy')->assertOk()->assertSee(self::NOW)->assertDontSee('backed up every night');

        $revisions = SettingRevision::query()->count();
        $this->migration()->up();
        $this->assertSame([$now, $revisions], [$this->live(), SettingRevision::query()->count()], 'a second time changes nothing');
        $this->migration()->down();
        $this->assertSame($earlier, $this->live());
    }

    public function test_words_of_the_newsroom_and_a_missing_page_are_left_alone(): void
    {
        $own = "## Retention\n\nOur own words about backups.\r\n\r\nMore.";
        Setting::put('page.privacy', $own);
        $this->migration()->up();
        $this->assertSame($own, $this->live());

        Setting::query()->whereKey('page.privacy')->delete();
        $this->migration()->up();
        $this->assertNull($this->live());
    }
}
