<?php

namespace Tests\Feature;

use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleRevision;
use App\Models\FactCheck;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function form(Article $a, array $overrides = []): array
    {
        return array_merge([
            'category_id' => $a->category_id, 'title' => $a->title, 'excerpt' => $a->excerpt, 'body' => $a->body,
            'body_format' => $a->body_format, 'kind' => $a->kind->value, 'status' => $a->status->value,
            'indexable' => 1, 'version' => $a->revision,
        ], $overrides);
    }

    public function test_author_cannot_publish_and_editor_cannot_approve_own_work(): void
    {
        $author = $this->staff(Role::Author);
        $a = $this->article($author);

        $this->signIn($author)->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published']))->assertSessionHasErrors('status');
        $this->assertSame(ArticleStatus::Draft, $a->fresh()->status);

        $editor = $this->staff(Role::Editor);
        $own = $this->article($editor);
        $this->signIn($editor)->post('/admin/articles/'.$own->id.'/review', ['decision' => 'approved', 'version' => $own->revision])->assertForbidden();
    }

    public function test_publication_requires_independent_approval_of_exact_content(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review']);

        // Not yet approved.
        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published']))->assertSessionHasErrors('status');

        // Approve, then publishing the unchanged content works.
        $this->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision])->assertRedirect();
        $a = $a->fresh(); // approval bumps the revision
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published']))->assertSessionHasNoErrors();
        $fresh = $a->fresh();
        $this->assertTrue($fresh->isVisible());
        $this->assertNotNull($fresh->first_published_at);
        $this->get($fresh->url())->assertOk();
    }

    public function test_changing_content_after_approval_invalidates_it(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review']);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision]);

        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published', 'title' => 'Sneaky new headline']))->assertSessionHasErrors('status');
        $this->assertFalse($a->fresh()->isVisible());
    }

    public function test_author_can_edit_only_own_drafts(): void
    {
        $author = $this->staff(Role::Author);
        $other = $this->staff(Role::Author);
        $mine = $this->article($author);
        $theirs = $this->article($other);
        $published = $this->published($author);

        $this->signIn($author)->put('/admin/articles/'.$mine->id, $this->form($mine, ['title' => 'Edited']))->assertRedirect();
        $this->put('/admin/articles/'.$theirs->id, $this->form($theirs, ['title' => 'Hijack']))->assertForbidden();
        $this->put('/admin/articles/'.$published->id, $this->form($published, ['title' => 'Late edit']))->assertForbidden();
        $this->get('/admin/articles/'.$theirs->id.'/edit')->assertForbidden();
    }

    public function test_embargo_blocks_early_publication_and_visibility(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review', 'embargo_until' => now()->addHours(3)]);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => 1]);
        $a = $a->fresh(); // approval bumps the revision

        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published', 'embargo_until' => now()->addHours(3)->format('Y-m-d\TH:i')]))->assertSessionHasErrors('embargo_until');
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'scheduled', 'publish_at' => now()->addHour()->format('Y-m-d\TH:i'), 'embargo_until' => now()->addHours(3)->format('Y-m-d\TH:i')]))->assertSessionHasErrors('publish_at');
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'scheduled', 'publish_at' => now()->addHours(4)->format('Y-m-d\TH:i'), 'embargo_until' => now()->addHours(3)->format('Y-m-d\TH:i')]))->assertSessionHasNoErrors();

        $this->get($a->url())->assertNotFound();
        $this->post('/admin/articles/'.$a->id.'/share')->assertSessionHasErrors('embargo_until');
        $this->travel(5)->hours();
        $this->get($a->fresh()->url())->assertOk();
    }

    public function test_fact_check_needs_signed_off_verdict_by_someone_else(): void
    {
        $author = $this->staff(Role::Author);
        $checker = $this->staff(Role::FactChecker);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'fact-check']);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => 1]);
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published']))->assertSessionHasErrors('kind');

        $this->signIn($author)->put('/admin/articles/'.$a->id.'/fact-check', ['claim' => 'A claim', 'claimant' => 'A speaker', 'rating' => 'false', 'rating_explanation' => 'Because evidence.'])->assertRedirect();
        $this->post('/admin/articles/'.$a->id.'/fact-check/sign-off')->assertForbidden();
        // The sign-off names the verdict the checker was shown (SEC-M2).
        $this->signIn($checker)->post('/admin/articles/'.$a->id.'/fact-check/sign-off', ['verdict' => FactCheck::first()->fingerprint()])->assertRedirect();
        $this->assertTrue(FactCheck::first()->isSignedOff());

        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a->fresh(), ['status' => 'published']))->assertSessionHasNoErrors();
        $this->get($a->fresh()->url())->assertOk()->assertSee('Our verdict: False')->assertSee('ClaimReview', false);
    }

    public function test_concurrent_saves_from_the_same_revision_only_one_wins(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->article($editor);
        $workflow = app(ArticleWorkflow::class);
        $input = $workflow->currentInput($a);

        $workflow->update($editor, $a, ['title' => 'First'] + $input, 1);
        $this->expectException(ValidationException::class);
        $workflow->update($editor, $a, ['title' => 'Second'] + $input, 1);
    }

    public function test_restore_creates_new_revision_and_keeps_publication_time(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->published($editor, null, ['title' => 'Original', 'publish_at' => now()->subDays(3), 'first_published_at' => now()->subDays(3)]);
        $workflow = app(ArticleWorkflow::class);
        $workflow->update($editor, $a, ['title' => 'Original'] + $workflow->currentInput($a), 1);
        $a = $a->fresh();
        $workflow->update($editor, $a, ['title' => 'Bad change'] + $workflow->currentInput($a), $a->revision);
        $a = $a->fresh();
        $originalPublish = $a->publish_at->toDateTimeString();

        $first = ArticleRevision::where('article_id', $a->id)->orderBy('id')->first();
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/revisions/'.$first->id.'/restore', ['version' => $a->revision])->assertRedirect();

        $restored = $a->fresh();
        $this->assertSame('Original', $restored->title);
        $this->assertSame($a->revision + 1, $restored->revision);
        $this->assertSame($originalPublish, $restored->publish_at->toDateTimeString());
        $this->assertDatabaseHas('audit_logs', ['event' => 'article.restored']);
    }

    public function test_archived_article_returns_410(): void
    {
        $a = $this->article($this->staff(), null, ['status' => 'archived']);
        $this->get($a->url())->assertStatus(410)->assertSee('removed');
    }

    public function test_publish_due_normalises_scheduled_articles(): void
    {
        $a = $this->article($this->staff(), null, ['status' => 'scheduled', 'publish_at' => now()->subMinute()]);
        $this->artisan('articles:publish-due')->assertSuccessful();
        $this->assertSame(ArticleStatus::Published, $a->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'article.auto_published']);
    }

    public function test_bulk_actions_respect_the_workflow(): void
    {
        $editor = $this->staff(Role::Editor);
        $draft = $this->article($editor);
        $other = $this->article($this->staff(Role::Author));
        $this->signIn($editor)->post('/admin/articles/bulk', ['ids' => [$draft->id, $other->id], 'action' => 'archive'])->assertRedirect();
        $this->assertSame(ArticleStatus::Archived, $draft->fresh()->status);

        $author = $this->staff(Role::Author);
        $this->signIn($author)->post('/admin/articles/bulk', ['ids' => [$draft->id], 'action' => 'draft'])->assertForbidden();
    }

    public function test_corrections_are_public_and_timestamped(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->published($editor);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/corrections', ['type' => 'correction', 'note' => 'An earlier version misstated the date.'])->assertRedirect();
        $this->get($a->url())->assertSee('An earlier version misstated the date.');
        $this->get('/corrections')->assertSee('An earlier version misstated the date.');
    }

    public function test_live_updates_appear_newest_first(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->published($editor, null, ['kind' => 'live']);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/live', ['headline' => 'First update', 'body' => 'One'])->assertRedirect();
        $this->travel(1)->minutes();
        $this->post('/admin/articles/'.$a->id.'/live', ['headline' => 'Second update', 'body' => 'Two'])->assertRedirect();
        $this->get($a->url())->assertSeeInOrder(['Second update', 'First update'])->assertSee('LiveBlogPosting', false);
    }
}
