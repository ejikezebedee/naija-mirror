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

    /** A retraction whose note cannot be filed (another correction holds the lock) still takes the story down and pauses the desk. */
    public function test_a_retraction_whose_note_is_not_filed_still_pauses_the_desk(): void
    {
        $article = $this->publishedStory();
        $held = Cache::lock('newsroom-corrections', 30);
        $this->assertTrue($held->get());
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'The figures were wrong; story retracted.', 'retraction' => true], $this->publishSecret)
            ->assertOk()->assertJsonPath('article.status', 'archived')->assertJsonPath('retraction_filed', false)->assertJsonPath('desk_paused', true);
        $held->release();
        $this->assertSame(0, Correction::query()->count());
        $this->assertStringContainsString('#'.$article->id, (string) app(NewsroomDesk::class)->pausedReason());
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.retraction_not_filed')->exists());
    }

    public function test_the_server_enforces_one_retraction_a_day_by_either_route(): void
    {
        $article = $this->publishedStory();
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'retraction', 'note' => 'This story is retracted: the figures were wrong.'], $this->publishSecret)
            ->assertCreated();
        // The retraction paused the desk; the owner resumes it the same day.
        app(NewsroomDesk::class)->resume();

        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'retraction', 'note' => 'A second retraction on the same day.'], $this->publishSecret)
            ->assertStatus(429)->assertJsonPath('error.code', 'retraction_daily_limit');
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'A second retraction on the same day.', 'retraction' => true], $this->publishSecret)
            ->assertStatus(429)->assertJsonPath('error.code', 'retraction_daily_limit');
        $this->assertSame(1, Correction::query()->where('type', 'retraction')->count());
        $this->assertSame('published', $article->fresh()?->status->value);

        // A plain take-down (no retraction note) is never limited.
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'Duplicate of an earlier story.'], $this->publishSecret)
            ->assertOk()->assertJsonPath('article.status', 'archived');
    }
}
