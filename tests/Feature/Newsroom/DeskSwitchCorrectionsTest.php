<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Correction;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Newsroom\NewsroomDesk;
use App\Services\NewsroomNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * Security audit 2026-12, finding NM-SEC-01 (docs/security/AUDIT-2026-12.md): the owner's kill switch and the desk's
 * pause must stop every automated write that readers see, not only new stories. Corrections (public notes) and restores
 * (a change of the story's text) were accepted with the desk switched off or paused, and the daily correction limits
 * existed only on the PC runner. Taking a story down (unpublish) stays possible: that is the safe direction.
 * SIMULATION: source reachability is answered by Http::fake.
 */
class DeskSwitchCorrectionsTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    private function publishedStory(): Article
    {
        $id = $this->verifiedPackage();

        return Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
    }

    public function test_the_kill_switch_stops_corrections_and_restores_but_not_take_downs(): void
    {
        $article = $this->publishedStory();
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();
        Setting::put('newsroom.ai_enabled', false);

        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'update', 'note' => 'Readers can find more details on this story elsewhere.'], $this->publishSecret)
            ->assertStatus(423)->assertJsonPath('error.code', 'desk_disabled');
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'retraction', 'note' => 'This story is withdrawn by the newsroom.'], $this->publishSecret)
            ->assertStatus(423)->assertJsonPath('error.code', 'desk_disabled');
        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)
            ->assertStatus(423)->assertJsonPath('error.code', 'desk_disabled');
        $this->assertSame(0, Correction::query()->count());
        $this->assertFalse(AuditLog::query()->where('event', 'newsroom.restored')->exists());

        // Taking the story down is still allowed with the desk off.
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'Taken down while the desk is off.'], $this->publishSecret)
            ->assertOk()->assertJsonPath('article.status', 'archived');
    }

    public function test_a_paused_desk_stops_corrections_and_restores(): void
    {
        $article = $this->publishedStory();
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();
        app(NewsroomDesk::class)->pause('test pause');

        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'], $this->publishSecret)
            ->assertStatus(423)->assertJsonPath('error.code', 'desk_paused');
        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)
            ->assertStatus(423)->assertJsonPath('error.code', 'desk_paused');
        $this->assertSame(0, Correction::query()->count());
    }

    public function test_the_server_enforces_the_daily_correction_limit(): void
    {
        $article = $this->publishedStory();
        foreach (range(1, 5) as $i) {
            $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'Correction number '.$i.' to this story.'], $this->publishSecret)
                ->assertCreated();
        }
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'A sixth correction on the same day.'], $this->publishSecret)
            ->assertStatus(429)->assertJsonPath('error.code', 'correction_daily_limit');
        $this->assertSame(5, Correction::query()->count());

        // A new day starts a new count.
        $this->travel(1)->days();
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'A correction on the next day.'], $this->publishSecret)
            ->assertCreated();
    }

    /** Review of the fix: a correction refused as busy wrote nothing, so the same Idempotency-Key works on the retry. */
    public function test_a_busy_correction_frees_its_key_for_the_retry(): void
    {
        $article = $this->publishedStory();
        $body = ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'];
        $held = Cache::lock('newsroom-corrections', 30);
        $this->assertTrue($held->get());
        $this->api('POST', '/stories/'.$article->id.'/corrections', $body, $this->publishSecret, 'fix-busy')
            ->assertStatus(503)->assertJsonPath('error.code', 'busy');
        $this->assertSame(0, Correction::query()->count());
        $held->release();

        $this->api('POST', '/stories/'.$article->id.'/corrections', $body, $this->publishSecret, 'fix-busy')->assertCreated();
        $this->assertSame(1, Correction::query()->count());
    }

    /**
     * PR 79 review (Codex): a correction that waited for the lock while a retraction paused the desk, or while the owner
     * switched it off, must see the new stop once it holds the lock. The race is simulated: the desk answers "open" to the
     * check before the lock and "paused" to the recheck inside it.
     */
    public function test_a_correction_waiting_for_the_lock_respects_a_pause_set_meanwhile(): void
    {
        $article = $this->publishedStory();
        $desk = Mockery::mock(NewsroomDesk::class, [app(AuditLogger::class), app(NewsroomNotifier::class)])->makePartial();
        $desk->shouldReceive('storyChangeBlock')->andReturn(null, ['code' => 'desk_paused', 'message' => 'The automated newsroom is paused: test', 'retry_after' => null]);
        $this->app->instance(NewsroomDesk::class, $desk);

        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'], $this->publishSecret)
            ->assertStatus(423)->assertJsonPath('error.code', 'desk_paused');
        $this->assertSame(0, Correction::query()->count());
    }

    /**
     * A retraction whose note cannot be filed because another correction holds the lock: the story is down at once and
     * the desk is paused (fail closed), and the answer is a retryable 503 that frees the Idempotency-Key (PR 79 review,
     * PR79-5), so the runner's retry with the same key files the note. Repeating the call is safe: an archived story is
     * not archived twice.
     */
    public function test_a_retraction_whose_note_is_busy_takes_the_story_down_pauses_and_can_be_retried(): void
    {
        $article = $this->publishedStory();
        $body = ['reason' => 'The figures were wrong; story retracted.', 'retraction' => true];
        $held = Cache::lock('newsroom-corrections', 30);
        $this->assertTrue($held->get());
        $this->api('POST', '/stories/'.$article->id.'/unpublish', $body, $this->publishSecret, 'retract-busy')
            ->assertStatus(503)->assertJsonPath('error.code', 'busy');
        $held->release();
        $this->assertSame('archived', $article->fresh()?->status->value);
        $this->assertSame(0, Correction::query()->count());
        $this->assertStringContainsString('#'.$article->id, (string) app(NewsroomDesk::class)->pausedReason());
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.retraction_not_filed')->exists());

        $this->api('POST', '/stories/'.$article->id.'/unpublish', $body, $this->publishSecret, 'retract-busy')
            ->assertOk()->assertJsonPath('article.status', 'archived')->assertJsonMissingPath('retraction_filed');
        $this->assertSame(1, Correction::query()->where('type', 'retraction')->count());
    }

    /**
     * PR 79 round 3, PR79-R2-6: busy retries of one take-down do not each log a new take-down. `newsroom.unpublished` is
     * written once, when the story actually goes down; a repeated "note not filed" row is marked as a retry.
     */
    public function test_busy_retries_of_a_retraction_log_one_take_down(): void
    {
        $article = $this->publishedStory();
        $body = ['reason' => 'The figures were wrong; story retracted.', 'retraction' => true];
        $held = Cache::lock('newsroom-corrections', 30);
        $this->assertTrue($held->get());
        foreach ([1, 2, 3] as $attempt) {
            $this->api('POST', '/stories/'.$article->id.'/unpublish', $body, $this->publishSecret, 'retract-busy-audit')
                ->assertStatus(503)->assertJsonPath('error.code', 'busy');
        }
        $held->release();
        $this->api('POST', '/stories/'.$article->id.'/unpublish', $body, $this->publishSecret, 'retract-busy-audit')->assertOk();

        $this->assertSame(1, AuditLog::query()->where('event', 'newsroom.unpublished')->count());
        $notFiled = AuditLog::query()->where('event', 'newsroom.retraction_not_filed')->orderBy('id')->get();
        $this->assertCount(3, $notFiled);
        $this->assertArrayNotHasKey('retry', (array) $notFiled[0]->context);
        $this->assertTrue((bool) ($notFiled[1]->context['retry'] ?? false));
        $this->assertTrue((bool) ($notFiled[2]->context['retry'] ?? false));
        $this->assertSame(1, Correction::query()->where('type', 'retraction')->count());
    }

    /**
     * PR 79 review, PR79-1: at the daily retraction limit a retraction by unpublish still takes the story down (the safe
     * direction) and pauses the desk; only the note is not filed (200, retraction_filed: false).
     */
    public function test_the_server_enforces_one_retraction_note_a_day_by_either_route_but_still_takes_the_story_down(): void
    {
        $article = $this->publishedStory();
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'retraction', 'note' => 'This story is retracted: the figures were wrong.'], $this->publishSecret)
            ->assertCreated();
        // The retraction paused the desk; the owner resumes it the same day.
        app(NewsroomDesk::class)->resume();

        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'retraction', 'note' => 'A second retraction on the same day.'], $this->publishSecret)
            ->assertStatus(429)->assertJsonPath('error.code', 'retraction_daily_limit');
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'A second retraction on the same day.', 'retraction' => true], $this->publishSecret)
            ->assertOk()->assertJsonPath('article.status', 'archived')->assertJsonPath('retraction_filed', false)->assertJsonPath('desk_paused', true);
        $this->assertSame(1, Correction::query()->where('type', 'retraction')->count());
        $this->assertSame('archived', $article->fresh()?->status->value);
        $this->assertStringContainsString('retraction_daily_limit', (string) app(NewsroomDesk::class)->pausedReason());
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.retraction_not_filed')->exists());
    }

    /**
     * PR 79 review, PR79-2: a correction carries the story revision its check read; if the story changed since (an
     * editor's change during a pause, say), the server refuses it with 409 so it is checked again.
     */
    public function test_a_correction_for_a_story_changed_since_its_check_is_refused(): void
    {
        $article = $this->publishedStory();
        $checked = (int) $article->revision;
        // SIMULATION: the story's revision moves on, as an edit would make it.
        Article::query()->whereKey($article->id)->update(['revision' => $checked + 1]);
        $note = ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'];

        $this->api('POST', '/stories/'.$article->id.'/corrections', $note + ['revision' => $checked], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->assertSame(0, Correction::query()->count());
        $this->api('POST', '/stories/'.$article->id.'/corrections', $note + ['revision' => $checked + 1], $this->publishSecret)
            ->assertCreated();
    }

    /** PR 79 review, PR79-4: a restore may not bring back text from before the story's latest correction. */
    public function test_a_restore_cannot_bring_back_text_from_before_a_correction(): void
    {
        $article = $this->publishedStory();
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();
        $this->travel(1)->minutes();
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'], $this->publishSecret)
            ->assertCreated();
        $this->travel(1)->minutes();

        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'restore_before_correction');
        $this->assertFalse(AuditLog::query()->where('event', 'newsroom.restored')->exists());
    }

    /**
     * Commit security review of eb14a38: timestamps have whole seconds, so a revision saved in the same second as the
     * correction counts as before it (refused: the safe side).
     */
    public function test_a_restore_to_a_revision_from_the_same_second_as_a_correction_is_refused(): void
    {
        $this->freezeTime();
        $article = $this->publishedStory();
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'], $this->publishSecret)
            ->assertCreated();

        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'restore_before_correction');
    }

    /**
     * Commit security review of eb14a38: a restore and a correction are serialised on one lock, so a correction filed
     * while a restore runs cannot slip past the "not before the latest correction" check.
     */
    public function test_a_restore_waits_for_a_correction_being_filed(): void
    {
        $article = $this->publishedStory();
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();
        $held = Cache::lock('newsroom-corrections', 30);
        $this->assertTrue($held->get());
        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret, 'restore-busy')
            ->assertStatus(503)->assertJsonPath('error.code', 'busy');
        $held->release();
        $this->assertFalse(AuditLog::query()->where('event', 'newsroom.restored')->exists());

        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret, 'restore-busy')->assertOk();
    }

    /** PR 79 review, PR79-4: restores have a daily limit of their own (default 5). */
    public function test_the_server_enforces_a_daily_restore_limit(): void
    {
        $article = $this->publishedStory();
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();
        foreach (range(1, 5) as $i) {
            $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)->assertOk();
        }
        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)
            ->assertStatus(429)->assertJsonPath('error.code', 'restore_daily_limit');
        $this->assertSame(5, AuditLog::query()->where('event', 'newsroom.restored')->count());

        $this->travel(1)->days();
        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)->assertOk();
    }
}
