<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\AuditLog;
use App\Models\Correction;
use App\Models\NewsroomPackage;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Newsroom\NewsroomDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

function debug_backtrace_has(string $function): bool
{
    return in_array($function, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true) || str_contains((new \Exception)->getTraceAsString(), 'NewsroomPublisher');
}

/**
 * A live story of the automated newsroom is updated or corrected by a package that names it (`change`): the same gates,
 * the same three tokens, the text and the open note to readers in one step.
 *
 * SIMULATION: source reachability is answered by Http::fake.
 */
class StoryChangeTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const NOTE = 'This story was updated with new reports from Punch.';

    private const HEADLINE = 'Nigeria central bank lifts lending rate to 27.5 per cent as inflation slows';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    private function live(array $overrides = []): Article
    {
        $id = $this->verifiedPackage($overrides);
        $answer = $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk();

        return Article::query()->findOrFail($answer->json('article.id'));
    }

    private function change(Article $article, array $change = [], array $package = []): array
    {
        return $this->validPackage($package + ['headline' => self::HEADLINE, 'sources' => $this->otherSources(),
            'change' => $change + ['story' => $article->id, 'revision' => $article->revision, 'type' => 'update', 'note' => self::NOTE]]);
    }

    private function refusedFor(array $package, string $why): void
    {
        $answer = $this->api('POST', '/packages/check', $package, $this->researchSecret)->assertOk()->assertJsonPath('ok', false);
        $this->assertStringContainsString($why, implode("\n", (array) $answer->json('gates.change.reasons')));
    }

    private function publishChange(array $package)
    {
        $submitted = $this->api('POST', '/packages', $package, $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret)->assertOk();

        return $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret);
    }

    public function test_a_live_story_gets_its_new_text_new_sources_and_an_open_note_at_the_same_address(): void
    {
        $article = $this->live();
        $old = $article->url();
        $this->travel(2)->hours();
        $answer = $this->publishChange($this->change($article))->assertOk()->assertJsonPath('outcome', 'published')->assertJsonPath('article.id', $article->id);

        $fresh = $article->fresh();
        $this->assertSame(self::HEADLINE, $fresh->title);
        $this->assertSame($old, $fresh->url());
        $this->assertSame($answer->json('article.revision'), $fresh->revision);
        $this->assertGreaterThan($article->revision, $fresh->revision);
        $this->assertTrue($fresh->publish_at->equalTo($article->publish_at));
        $this->assertTrue($fresh->content_updated_at->gt($article->content_updated_at ?? $article->publish_at));
        $this->assertSame(1, Article::query()->count());
        $this->assertSame(array_column($this->otherSources(), 'url'), ArticleSource::query()->where('article_id', $article->id)->orderBy('position')->pluck('url')->all());
        $note = Correction::query()->sole();
        $this->assertSame(['update', self::NOTE, $this->desk->id], [$note->type, $note->note, $note->user_id]);
        $this->get($old)->assertOk()->assertSee(self::HEADLINE)->assertSee(self::NOTE)->assertSee('Corrections and updates');
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.story_changed')->exists());
        $this->assertFalse($fresh->editedByStaff());
    }

    public function test_a_correction_is_shown_as_a_correction(): void
    {
        $article = $this->live();
        $this->publishChange($this->change($article, ['type' => 'correction', 'note' => 'An earlier version of this story gave a wrong rate. We have corrected it.']))->assertOk();
        $this->get($article->fresh()->url())->assertOk()->assertSee('Correction')->assertSee('gave a wrong rate');
    }

    public function test_a_change_is_no_new_story_for_the_limits(): void
    {
        config(['newsroom_api.min_gap_seconds' => 3600, 'newsroom_api.daily_limit' => 1]);
        $article = $this->live();
        $this->publishChange($this->change($article))->assertOk();
        $desk = app(NewsroomDesk::class);
        $this->assertSame(1, $desk->publishedToday());
        $this->assertNull($desk->correctionLimitBlock((int) $this->desk->id, false));
        config(['newsroom_api.correction_daily_limit' => 1]);
        $this->assertNull($desk->correctionLimitBlock((int) $this->desk->id, false), 'a change does not use up the limit of separate notes');
    }

    public function test_changes_have_their_own_day_limit_and_obey_the_switch_and_the_pause(): void
    {
        config(['newsroom_api.change_daily_limit' => 1]);
        $article = $this->live();
        $this->api('GET', '/status', [], $this->publishSecret)->assertJsonPath('desk.changes_remaining_today', 1);
        $this->publishChange($this->change($article))->assertOk();
        $this->api('GET', '/status', [], $this->publishSecret)->assertJsonPath('desk.changes_remaining_today', 0);
        $article = $article->fresh();
        $again = $this->change($article, [], ['headline' => 'Lending rate goes up to 27.5 per cent in Nigeria', 'sources' => $this->otherSources('b')]);
        $this->publishChange($again)->assertStatus(429)->assertJsonPath('error.code', 'change_daily_limit');
        $this->assertSame(self::HEADLINE, $article->fresh()->title);
        app(NewsroomDesk::class)->pause('test');
        config(['newsroom_api.change_daily_limit' => 5]);
        $id = NewsroomPackage::query()->where('status', NewsroomPackage::HELD)->sole()->id;
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertStatus(423)->assertJsonPath('error.code', 'desk_paused');
    }

    public function test_only_the_desks_own_untouched_live_story_can_be_changed(): void
    {
        $article = $this->live();
        $human = $this->article($this->staff());
        $this->refusedFor($this->change($article, ['story' => $human->id, 'revision' => (int) $human->revision]), 'not_ours');
        $this->refusedFor($this->change($article, ['story' => 999999]), 'not_found');
        $this->refusedFor($this->change($article, ['revision' => $article->revision + 1]), 'revision_changed');

        $editor = $this->staff(\App\Enums\Role::Editor);
        $workflow = app(ArticleWorkflow::class);
        $edited = $workflow->update($editor, $article, ['title' => 'A person wrote this headline'] + $workflow->currentInput($article), $article->revision);
        $this->refusedFor($this->change($edited), 'staff_edited');
    }

    public function test_a_story_that_a_person_changes_in_the_last_moment_is_not_overwritten(): void
    {
        $article = $this->live();
        $submitted = $this->api('POST', '/packages', $this->change($article), $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret)->assertOk();
        $workflow = app(ArticleWorkflow::class);
        $editor = $this->staff(\App\Enums\Role::Editor);
        $workflow->update($editor, $article, ['title' => 'A person wrote this headline'] + $workflow->currentInput($article), $article->revision);
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertStatus(422)->assertJsonPath('outcome', 'refused');
        $this->assertSame('A person wrote this headline', $article->fresh()->title);
        $this->assertSame(0, Correction::query()->count());
        $this->assertSame(2, ArticleSource::query()->where('article_id', $article->id)->count());
    }

    public function test_a_story_taken_down_retracted_or_too_old_is_left_alone(): void
    {
        $article = $this->live();
        $this->travel(5)->days();
        $this->refusedFor($this->change($article), 'too_old');
        $this->travelBack();
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'Taken down for a test.'], $this->publishSecret)->assertOk();
        $this->refusedFor($this->change($article->fresh()), 'not_live');
    }

    public function test_the_note_is_held_to_the_same_rules_as_the_story(): void
    {
        $article = $this->live();
        $this->refusedFor($this->change($article, ['note' => 'The number of dead rose to 4,711 in the night.']), 'figure');
        $this->refusedFor($this->change($article, ['note' => 'See <b>this</b> for more about the story.']), 'plain text');
        $this->refusedFor($this->change($article, ['note' => 'An earlier version said “the governor stole the money of the state”.']), 'quotes');
        $copied = 'The Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday, the monetary policy committee said.';
        $this->refusedFor($this->change($article, ['note' => $copied]), 'copied');
        // Our own earlier words may be named in the note.
        $this->api('POST', '/packages/check', $this->change($article, ['type' => 'correction', 'note' => 'An earlier headline read: “'.$article->title.'”. We have corrected it.']), $this->researchSecret)
            ->assertOk()->assertJsonPath('ok', true);
    }

    public function test_a_correction_may_make_a_story_shorter_but_an_update_may_not(): void
    {
        $article = $this->live();
        $body = trim((string) $this->validPackage()['body']);
        $paragraphs = preg_split('/\n\s*\n/', $body);
        while (count($paragraphs) > 2 && Article::countWords(implode("\n\n", $paragraphs)) >= 150) {
            array_splice($paragraphs, -2, 1);
        }
        $short = implode("\n\n", $paragraphs);
        $this->assertGreaterThanOrEqual(80, Article::countWords($short));
        $this->assertLessThan(150, Article::countWords($short));
        Article::query()->whereKey($article->id)->update(['body' => str_repeat('word ', 400)]);
        foreach (['correction' => false, 'update' => true] as $type => $refused) {
            $reasons = implode("\n", $this->api('POST', '/packages/check', $this->change($article, ['type' => $type], ['body' => $short]), $this->researchSecret)->assertOk()->json('reasons'));
            $this->assertSame($refused, str_contains($reasons, '150 to 2000 are required'), $reasons);
        }
    }

    public function test_an_update_of_a_short_story_must_keep_most_of_its_length(): void
    {
        $article = $this->live();
        $paragraphs = preg_split('/\n\s*\n/', trim((string) $this->validPackage()['body']));
        while (count($paragraphs) > 2 && Article::countWords(implode("\n\n", $paragraphs)) >= 150) {
            array_splice($paragraphs, -2, 1);
        }
        $short = implode("\n\n", $paragraphs);
        $words = Article::countWords($short);
        Article::query()->whereKey($article->id)->update(['body' => 'word '.str_repeat('word ', $words)]);  // an earlier correction left it short
        $reasons = fn () => implode("\n", $this->api('POST', '/packages/check', $this->change($article, ['type' => 'update'], ['body' => $short]), $this->researchSecret)->assertOk()->json('reasons'));
        $this->assertStringNotContainsString('are required', $reasons());
        Article::query()->whereKey($article->id)->update(['body' => str_repeat('word ', (int) ($words * 1.4))]);
        $this->assertStringContainsString('to 2000 are required', $reasons());
    }

    public function test_the_note_may_name_an_outlet_with_a_number_in_its_name(): void
    {
        $article = $this->live();
        ArticleSource::query()->where('article_id', $article->id)->where('position', 1)->update(['outlet' => 'Two News 24', 'publisher' => 'Two News 24']);
        $this->assertTrue(ArticleSource::query()->where('outlet', 'Two News 24')->exists());
        $this->api('POST', '/packages/check', $this->change($article, ['type' => 'correction', 'note' => 'This story was corrected, because Two News 24 has corrected or withdrawn a report that it used.']), $this->researchSecret)
            ->assertOk()->assertJsonPath('gates.change.pass', true);
    }

    private function person(Article $article, string $type = 'correction'): Correction
    {
        return Correction::query()->create(['article_id' => $article->id, 'user_id' => $this->staff(\App\Enums\Role::Editor)->id, 'type' => $type, 'note' => 'The rate in this story was wrong.', 'published_at' => now()]);
    }

    public function test_a_story_a_person_has_written_a_note_on_is_left_alone(): void
    {
        $article = $this->live();
        $this->person($article);
        $this->refusedFor($this->change($article), 'staff_edited');
    }

    public function test_a_note_filed_after_the_gates_ran_still_stops_the_change(): void
    {
        $article = $this->live();
        $done = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$done, $article) {
            if (! $done && NewsroomPackage::query()->where('status', NewsroomPackage::VERIFIED)->exists() && debug_backtrace_has('change')) {
                $done = true;
                $this->person($article, 'retraction');
            }
        });
        $status = $this->publishChange($this->change($article))->status();
        $this->assertTrue($done);
        $this->assertSame(409, $status);
        $this->assertNotSame(self::HEADLINE, $article->fresh()->title);
        $this->assertFalse(Correction::query()->where('user_id', $this->desk->id)->exists());
    }

    public function test_a_change_keeps_telling_the_same_story(): void
    {
        $article = $this->live();
        $this->refusedFor($this->change($article, [], ['headline' => 'Rangers beat Pillars in Enugu to win national cup final', 'summary' => 'Two late goals gave the home side the trophy before a full stadium on Sunday.']), 'other_story');
    }

    public function test_the_replaced_sources_stay_on_record_and_still_count_as_this_story(): void
    {
        $article = $this->live();
        $old = ArticleSource::query()->where('article_id', $article->id)->orderBy('position')->pluck('url')->all();
        $this->publishChange($this->change($article))->assertOk();
        $record = AuditLog::query()->where('event', 'newsroom.story_changed')->sole();
        foreach ($old as $url) {
            $this->assertStringContainsString($url, str_replace('\\', '', (string) json_encode($record->getAttributes())));
        }
        $again = $this->validPackage(['headline' => 'Borrowers in Lagos brace for dearer loans']);
        $this->assertFalse($this->api('POST', '/packages/check', $again, $this->researchSecret)->assertOk()->json('gates.duplicate.pass'));
    }

    public function test_a_moved_story_does_not_count_toward_the_automatic_pause(): void
    {
        config(['newsroom_api.refusals_to_pause' => 2]);
        $article = $this->live();
        $before = app(NewsroomDesk::class)->refusals('submit');
        for ($i = 0; $i < 3; $i++) {
            $this->api('POST', '/packages', $this->change($article, ['revision' => $article->revision + 1]), $this->researchSecret)->assertStatus(422);
        }
        $this->assertSame($before, app(NewsroomDesk::class)->refusals('submit'));
        $this->assertNull(app(NewsroomDesk::class)->pausedReason());
    }

    public function test_the_note_may_not_name_the_page_of_an_unlinked_source_of_the_old_story(): void
    {
        $article = $this->live();
        ArticleSource::query()->where('article_id', $article->id)->where('position', 1)->update(['url' => 'https://hidden-movement.example/post/1', 'on_movement_site' => true, 'source_type' => 'movement_statement']);
        $this->refusedFor($this->change($article, ['note' => 'This story was corrected after a look at hidden-movement.example again.']), 'names');
    }

    public function test_the_places_of_a_changed_story_follow_the_new_text(): void
    {
        $article = $this->live(['countries' => ['kenya']]);
        $this->assertSame(['kenya'], $article->tags()->pluck('slug')->all());
        $article->tags()->attach($mine = \App\Models\Tag::query()->firstOrCreate(['slug' => 'kept-topic'], ['name' => 'Kept topic']));
        $this->publishChange($this->change($article, [], ['countries' => ['ghana']]))->assertOk();
        $this->assertEqualsCanonicalizing(['ghana', 'kept-topic'], $article->fresh()->tags()->pluck('slug')->all());
    }

    public function test_an_empty_change_is_a_wrong_shape(): void
    {
        $this->live();
        $this->api('POST', '/packages', ['change' => []] + $this->validPackage(['headline' => self::HEADLINE, 'sources' => $this->otherSources()]), $this->researchSecret)->assertStatus(422)->assertJsonValidationErrors('change');
    }

    public function test_a_change_must_change_something_and_stay_in_its_section(): void
    {
        $article = $this->live();
        $this->refusedFor($this->change($article, [], ['headline' => $article->title, 'sources' => $this->validPackage()['sources']]), 'nothing_changed');
        \App\Models\Category::firstOrCreate(['slug' => 'world'], ['name' => 'World', 'description' => 'World news.']);
        $this->refusedFor($this->change($article, [], ['section' => 'world']), 'section');
        $this->refusedFor($this->change($article, [], ['slug' => 'another-address']), 'slug');
    }

    public function test_a_wrong_shape_is_refused_before_anything_is_stored(): void
    {
        $article = $this->live();
        foreach ([['type' => 'retraction'], ['note' => 'short'], ['revision' => 0], ['story' => 'x'], ['more' => 1]] as $wrong) {
            $this->api('POST', '/packages', $this->change($article, $wrong), $this->researchSecret)->assertStatus(422);
        }
        $this->assertSame(1, NewsroomPackage::query()->count());
    }

    public function test_while_people_must_approve_a_live_story_is_never_taken_down_by_a_change(): void
    {
        $article = $this->live();
        config(['newsroom.independent_approval' => true]);
        $this->refusedFor($this->change($article), 'needs_person');
        $this->assertTrue($article->fresh()->isVisible());
    }

    public function test_an_old_drawn_cover_with_the_old_headline_goes_but_a_photo_stays(): void
    {
        $cover = $this->api('POST', '/media/cover', ['headline' => $this->validPackage()['headline'], 'desk' => 'nigeria'], $this->researchSecret)->assertCreated()->json('media.id');
        $article = $this->live(['image_media_id' => $cover]);
        $this->assertSame($cover, $article->lead_media_id);
        $this->publishChange($this->change($article))->assertOk()->assertJsonPath('article.lead_media_id', null);

        $article = $article->fresh();
        $new = $this->api('POST', '/media/cover', ['headline' => 'Lending rate goes up to 27.5 per cent in Nigeria', 'desk' => 'nigeria'], $this->researchSecret)->assertCreated()->json('media.id');
        $this->publishChange($this->change($article, [], ['headline' => 'Lending rate goes up to 27.5 per cent in Nigeria', 'sources' => $this->otherSources('b'), 'image_media_id' => $new]))
            ->assertOk()->assertJsonPath('article.lead_media_id', $new);

        \App\Models\Media::query()->whereKey($new)->update(['license' => 'CC BY 4.0', 'source_url' => 'https://commons.wikimedia.org/x']);
        $this->publishChange($this->change($article->fresh(), [], ['headline' => self::HEADLINE, 'sources' => $this->otherSources('c')]))
            ->assertOk()->assertJsonPath('article.lead_media_id', $new);
    }

    public function test_a_graphic_with_the_facts_of_a_story_goes_when_the_story_changes(): void
    {
        $this->category('transfer-mirror', $this->category('sports'));
        // Football without a transfer: any other text would wait for the owner in this section (TransferProof).
        $play = ['section' => 'transfer-mirror', 'headline' => 'Dayo Testman trains with the team before the cup final', 'summary' => 'The striker trained before the match, and the coach was pleased with him.'];
        $media = \App\Models\Media::query()->findOrFail($this->api('POST', '/media/cover', ['headline' => $play['headline'], 'desk' => 'football'], $this->researchSecret)->assertCreated()->json('media.id'));
        $media->forceFill(['license' => \App\Services\Newsroom\DrawnCovers::GRAPHIC])->save();
        $article = $this->live(['image_media_id' => $media->id] + $play);
        $this->publishChange($this->change($article, [], ['headline' => 'Dayo Testman trains with the team again before the cup final'] + $play))->assertOk()->assertJsonPath('article.lead_media_id', null);
        $this->publishChange($this->change($article->fresh(), [], ['headline' => 'Dayo Testman trains alone before the cup final', 'sources' => $this->otherSources('b'), 'image_media_id' => $media->id] + $play))
            ->assertOk()->assertJsonPath('article.lead_media_id', $media->id);
    }

    public function test_the_list_of_stories_names_the_last_package_so_that_a_lost_answer_can_be_settled(): void
    {
        $article = $this->live();
        $first = NewsroomPackage::query()->sole()->id;
        $this->api('GET', '/stories?ai=1', [], $this->publishSecret)->assertOk()->assertJsonPath('stories.0.package_id', $first);
        $this->publishChange($this->change($article))->assertOk();
        $this->api('GET', '/stories?ai=1', [], $this->publishSecret)->assertOk()->assertJsonPath('stories.0.package_id', $first + 1);
    }

    public function test_the_same_request_twice_changes_the_story_once(): void
    {
        $article = $this->live();
        $submitted = $this->api('POST', '/packages', $this->change($article), $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret)->assertOk();
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret, 'same')->assertOk();
        $revision = $article->fresh()->revision;
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret, 'same')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertStatus(409);
        $this->assertSame([$revision, 1], [$article->fresh()->revision, Correction::query()->count()]);
    }
}
