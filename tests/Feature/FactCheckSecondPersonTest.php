<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleRevision;
use App\Models\FactCheck;
use App\Models\User;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * SEC-M2 (security audit 2026-12): a fact-check verdict (the "Our verdict" box on a fact-check story, written on the
 * admin screen) is shown to readers only after a second person signs it off: never the person who saved that verdict,
 * never the story's author, whatever NEWSROOM_INDEPENDENT_APPROVAL says. On a public story only an editor of its
 * section may change the verdict. Enforced in ArticleWorkflow. The automated newsroom never writes fact-check stories
 * or verdicts (config newsroom_api.kinds), so its automatic publishing is untouched.
 */
class FactCheckSecondPersonTest extends TestCase
{
    use RefreshDatabase;

    private const VERDICT = ['claim' => 'A claim', 'claimant' => 'A speaker', 'rating' => 'false', 'rating_explanation' => 'Because evidence.'];

    protected function setUp(): void
    {
        parent::setUp();
        // Production runs in single-editor mode (SECURITY-ASSESSMENT NR-R9): the rule must hold there.
        config(['newsroom.independent_approval' => false]);
    }

    private function form(Article $a, array $overrides = []): array
    {
        return array_merge([
            'category_id' => $a->category_id, 'title' => $a->title, 'excerpt' => $a->excerpt, 'body' => $a->body,
            'body_format' => $a->body_format, 'kind' => $a->kind->value, 'status' => $a->status->value,
            'indexable' => 1, 'version' => $a->revision,
        ], $overrides);
    }

    private function signOff(Article $article): \Illuminate\Testing\TestResponse
    {
        $check = FactCheck::query()->where('article_id', $article->id)->firstOrFail();

        return $this->post('/admin/articles/'.$article->id.'/fact-check/sign-off', ['verdict' => $check->fingerprint()]);
    }

    private function publishedFactCheck(User $author, User $saver, User $signer): Article
    {
        $article = $this->article($author, null, ['status' => 'published', 'kind' => 'fact-check', 'published_at' => now()]);
        FactCheck::query()->create(['article_id' => $article->id] + self::VERDICT + ['saved_by' => $saver->id, 'checked_by' => $signer->id, 'checked_at' => now()]);

        return $article;
    }

    public function test_the_person_who_saved_a_verdict_cannot_sign_it_off(): void
    {
        $author = $this->staff(Role::Author);
        $checker = $this->staff(Role::FactChecker);
        $other = $this->staff(Role::FactChecker);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'fact-check']);

        $this->signIn($checker)->put('/admin/articles/'.$a->id.'/fact-check', self::VERDICT)->assertRedirect();
        $this->assertSame($checker->id, (int) FactCheck::first()->saved_by);
        $this->signOff($a)->assertForbidden();
        $this->assertFalse(FactCheck::first()->isSignedOff());

        $this->signIn($other);
        $this->signOff($a)->assertRedirect();
        $this->assertTrue(FactCheck::first()->isSignedOff());
        $this->assertSame($other->id, (int) FactCheck::first()->checked_by);
    }

    public function test_the_stories_author_cannot_sign_off_even_in_single_editor_mode(): void
    {
        $editor = $this->staff(Role::Editor);
        $checker = $this->staff(Role::FactChecker);
        $a = $this->article($editor, null, ['status' => 'review', 'kind' => 'fact-check']);

        $this->signIn($checker)->put('/admin/articles/'.$a->id.'/fact-check', self::VERDICT)->assertRedirect();
        $this->signIn($editor);
        $this->signOff($a)->assertForbidden();
        $this->assertFalse(FactCheck::first()->isSignedOff());
    }

    public function test_an_editor_cannot_save_sign_off_and_publish_a_verdict_alone(): void
    {
        $editor = $this->staff(Role::Editor);
        $author = $this->staff(Role::Author);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'fact-check']);

        $this->signIn($editor)->put('/admin/articles/'.$a->id.'/fact-check', self::VERDICT)->assertRedirect();
        $this->signOff($a)->assertForbidden();
        $this->put('/admin/articles/'.$a->id, $this->form($a->fresh(), ['status' => 'published']))->assertSessionHasErrors('kind');
        $this->assertFalse($a->fresh()->status->isPublicState());
    }

    public function test_the_workflow_itself_refuses_a_self_sign_off(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'fact-check']);
        $workflow = app(ArticleWorkflow::class);
        $check = $workflow->saveFactCheck($editor, $a, self::VERDICT);

        $this->expectException(AuthorizationException::class);
        $workflow->signOffFactCheck($editor, $a, $check->fingerprint());
    }

    public function test_a_sign_off_is_for_the_exact_verdict_the_signer_saw(): void
    {
        $author = $this->staff(Role::Author);
        $checker = $this->staff(Role::FactChecker);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'fact-check']);
        $this->signIn($checker)->put('/admin/articles/'.$a->id.'/fact-check', self::VERDICT)->assertRedirect();
        $seen = FactCheck::first()->fingerprint();
        // The verdict changes after the editor opened the page.
        $this->put('/admin/articles/'.$a->id.'/fact-check', ['rating' => 'true'] + self::VERDICT)->assertRedirect();

        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/fact-check/sign-off', ['verdict' => $seen])->assertSessionHasErrors('verdict');
        $this->post('/admin/articles/'.$a->id.'/fact-check/sign-off')->assertSessionHasErrors('verdict');
        $this->assertFalse(FactCheck::first()->isSignedOff());
    }

    public function test_a_verdict_saved_before_this_rule_must_be_saved_again_before_sign_off(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'fact-check']);
        FactCheck::query()->create(['article_id' => $a->id] + self::VERDICT);

        $this->signIn($editor);
        $this->signOff($a)->assertSessionHasErrors('verdict');
        $this->assertFalse(FactCheck::first()->isSignedOff());
    }

    public function test_only_an_editor_may_change_the_verdict_of_a_public_story_and_it_is_hidden_until_signed_off_again(): void
    {
        $author = $this->staff(Role::Author);
        $checker = $this->staff(Role::FactChecker);
        $editor = $this->staff(Role::Editor);
        $second = $this->staff(Role::Editor);
        $a = $this->publishedFactCheck($author, $checker, $editor);
        $this->get($a->url())->assertOk()->assertSee('Our verdict: False');

        // A fact-checker (no articles.edit-any) cannot flip a live verdict.
        $this->signIn($checker)->put('/admin/articles/'.$a->id.'/fact-check', ['rating' => 'true'] + self::VERDICT)->assertForbidden();
        $this->assertSame('false', FactCheck::first()->rating->value);

        // An editor can; the change is recorded as a revision and readers see no verdict until someone else signs it off.
        $revisions = ArticleRevision::query()->where('article_id', $a->id)->count();
        $this->signIn($editor)->put('/admin/articles/'.$a->id.'/fact-check', ['rating' => 'true'] + self::VERDICT)->assertRedirect();
        $this->assertFalse(FactCheck::first()->isSignedOff());
        $this->assertSame($revisions + 1, ArticleRevision::query()->where('article_id', $a->id)->count());
        $this->assertSame('fact_check_saved', ArticleRevision::query()->where('article_id', $a->id)->latest('id')->first()->event);
        $this->post('/logout');
        $this->get($a->url())->assertOk()->assertDontSee('Our verdict')->assertDontSee('ClaimReview', false);

        $this->signIn($editor);
        $this->signOff($a)->assertForbidden();
        $this->signIn($second);
        $this->signOff($a)->assertRedirect();
        $this->post('/logout');
        $this->get($a->url())->assertOk()->assertSee('Our verdict: True');
    }

    public function test_a_signer_who_may_not_edit_the_verdict_still_sees_it_in_full(): void
    {
        // PR 88 review (Codex): once a story is public only editors may change the verdict, but a fact-checker may sign
        // it off, so the admin page shows the saved verdict read-only to them, never an unseen verdict to approve.
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $checker = $this->staff(Role::FactChecker);
        $a = $this->publishedFactCheck($author, $editor, $checker);
        $this->signIn($editor)->put('/admin/articles/'.$a->id.'/fact-check', ['claim' => 'The bridge cost N9bn', 'claimant' => 'A governor',
            'rating' => 'misleading', 'rating_explanation' => 'Records show N4bn.', 'claim_date' => '2026-12-01'])->assertRedirect();

        $this->signIn($checker)->get('/admin/articles/'.$a->id.'/edit')->assertOk()
            ->assertSee('The bridge cost N9bn')->assertSee('A governor')->assertSee('Records show N4bn.')
            ->assertSee(\App\Enums\FactCheckRating::from('misleading')->label())
            ->assertSee('name="verdict" value="'.FactCheck::first()->fingerprint().'"', false)
            ->assertDontSee('name="rating_explanation"', false);
    }

    public function test_publication_refuses_a_verdict_signed_off_by_the_person_who_saved_it(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'fact-check']);
        // A row written around the sign-off check (for example before this rule existed, or by hand in the database).
        FactCheck::query()->create(['article_id' => $a->id] + self::VERDICT + ['saved_by' => $editor->id, 'checked_by' => $editor->id, 'checked_at' => now()]);

        try {
            app(ArticleWorkflow::class)->update($editor, $a->fresh(), ['status' => 'published'] + app(ArticleWorkflow::class)->currentInput($a->fresh()), $a->fresh()->revision);
            $this->fail('A verdict signed off by the person who saved it was published.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('kind', $e->errors());
        }
        $this->assertFalse($a->fresh()->status->isPublicState());
    }

    public function test_a_fact_check_published_before_this_rule_can_still_be_edited(): void
    {
        // PR88-1: on main, single-editor mode let an editor sign off their own fact check (checked_by = author, no
        // saved_by). Such a story stays editable: the rule applies to verdicts saved since, and to a first publication.
        $editor = $this->staff(Role::Editor);
        $second = $this->staff(Role::Editor);
        $a = $this->article($editor, null, ['status' => 'published', 'kind' => 'fact-check', 'published_at' => now()]);
        FactCheck::query()->create(['article_id' => $a->id] + self::VERDICT + ['checked_by' => $editor->id, 'checked_at' => now()]);
        $workflow = app(ArticleWorkflow::class);

        $workflow->update($editor, $a->fresh(), ['title' => 'Fixed headline typo'] + $workflow->currentInput($a->fresh()), $a->fresh()->revision);
        $this->assertSame('Fixed headline typo', $a->fresh()->title);

        $this->signIn($second)->put('/admin/articles/'.$a->id, $this->form($a->fresh(), ['title' => 'Second editor headline']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Second editor headline', $a->fresh()->title);
        $this->assertTrue($a->fresh()->status->isPublicState());
        $this->assertTrue(FactCheck::first()->isSignedOff());
    }

    public function test_a_self_signed_legacy_verdict_still_blocks_a_first_publication(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->article($editor, null, ['status' => 'review', 'kind' => 'fact-check']);
        FactCheck::query()->create(['article_id' => $a->id] + self::VERDICT + ['checked_by' => $editor->id, 'checked_at' => now()]);

        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a->fresh(), ['status' => 'published']))->assertSessionHasErrors('kind');
        $this->assertFalse($a->fresh()->status->isPublicState());
    }

    public function test_the_automated_newsroom_never_publishes_fact_check_stories(): void
    {
        // The scope of the second-person rule: the automated desk's story kinds exclude fact checks, so its automatic
        // publishing (three separate tokens: submitter, verifier, publisher) is not touched by SEC-M2.
        $this->assertNotContains('fact-check', config('newsroom_api.kinds'));
    }
}
