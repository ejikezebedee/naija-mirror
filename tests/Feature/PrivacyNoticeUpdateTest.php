<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\SettingRevision;
use App\Support\PublisherPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The migration that brings the live privacy notice (setting page.privacy) up to date with the standard text in
 * resources/content/pages/privacy.md: only paragraphs that still have the earlier standard wording change.
 */
class PrivacyNoticeUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_12_000900_privacy_notice_comments_and_statistics.php';

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }

    /** The standard text as this migration left it: its sentence about backups was changed later (PrivacyBackupSentenceTest). */
    private function textOfThisMigration(): string
    {
        $later = new \ReflectionClass(require database_path('migrations/2026_12_30_0502_privacy_backup_sentence.php'));
        $text = str_replace((string) $later->getConstant('NOW'), (string) $later->getConstant('EARLIER'), PublisherPages::default('page.privacy'), $times);
        $this->assertSame(1, $times);

        return $text;
    }

    /** The standard text as it was before this migration: every paragraph in its earlier wording. */
    private function earlierText(): string
    {
        $text = $this->textOfThisMigration();
        foreach ($this->paragraphs() as [$earlier, $now]) {
            $this->assertSame(1, substr_count($text, $now), 'the standard text has the new wording once');
            $text = str_replace($now, $earlier, $text);
        }

        return $text;
    }

    /** @return list<array{0: string, 1: string}> */
    private function paragraphs(): array
    {
        $constant = new \ReflectionClassConstant($this->migration(), 'PARAGRAPHS');

        return $constant->getValue();
    }

    public function test_an_unedited_live_notice_gets_the_new_standard_text_and_keeps_the_old_one_as_a_revision(): void
    {
        $earlier = $this->earlierText();
        $this->assertStringContainsString('the same daily-changing pseudonymous code', $earlier);
        Setting::put('page.privacy', $earlier);
        $revisions = SettingRevision::query()->where('key', 'page.privacy')->count();

        $this->migration()->up();

        $this->assertSame($this->textOfThisMigration(), Setting::query()->find('page.privacy')->value);
        $this->assertSame($revisions + 1, SettingRevision::query()->where('key', 'page.privacy')->count());
        $this->assertSame($earlier, SettingRevision::query()->where('key', 'page.privacy')->latest('id')->first()->value);

        // Running it again changes nothing; down() restores the earlier wording.
        $this->migration()->up();
        $this->assertSame($this->textOfThisMigration(), Setting::query()->find('page.privacy')->value);
        $this->migration()->down();
        $this->assertSame($earlier, Setting::query()->find('page.privacy')->value);

        $this->get('/privacy')->assertOk()->assertSee('daily-changing pseudonymous code');
    }

    public function test_paragraphs_the_newsroom_edited_are_left_alone(): void
    {
        $earlier = $this->earlierText();
        // The newsroom rewrote the comments paragraph themselves; everything else is still the earlier standard.
        $edited = str_replace('The display name you choose, your comment and the same daily-changing pseudonymous code',
            'Our own wording about comments', $earlier);
        $this->assertNotSame($earlier, $edited);
        Setting::put('page.privacy', $edited);

        $this->migration()->up();

        $live = Setting::query()->find('page.privacy')->value;
        $this->assertStringContainsString('Our own wording about comments', $live);
        $this->assertStringNotContainsString('Deleting your comments', $live);
        // The other paragraphs were updated.
        $this->assertStringContainsString('## Sharing stories', $live);
        $this->assertStringContainsString('each backup is kept for 14 days', $live);
        $this->assertStringContainsString('random secret that changes every day', $live);
    }

    public function test_the_page_shows_the_new_comment_rules(): void
    {
        Setting::put('page.privacy', $this->earlierText());
        $this->migration()->up();

        $this->get('/privacy')->assertOk()
            ->assertSee('we keep only a code made from it with a secret key')
            ->assertSee('deleted automatically after 90 days')
            ->assertSee('You cannot delete a comment yourself')
            ->assertSee('Deleting a comment also deletes the replies under it')
            ->assertSee('/contact?category=privacy', false)
            ->assertDontSee('the same daily-changing pseudonymous code');
    }

    public function test_a_missing_or_empty_notice_is_not_created(): void
    {
        Setting::query()->whereKey('page.privacy')->delete();
        $this->migration()->up();
        $this->assertNull(Setting::query()->find('page.privacy'));
    }
}
