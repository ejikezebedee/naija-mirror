<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\AssignmentNotice;
use App\Models\Article;
use App\Models\ArticleApproval;
use App\Models\Assignment;
use App\Models\Desk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Newsroom roles from the owner's role matrix, desks with section-scoped rights, and assignments. */
class NewsroomManagementTest extends TestCase
{
    use RefreshDatabase;

    private function deskFor(User $member, string $section = 'politics', bool $lead = true): Desk
    {
        $desk = Desk::create(['name' => ucfirst($section).' desk', 'slug' => $section.'-desk']);
        $desk->categories()->attach($this->category($section)->id);
        $desk->members()->attach($member->id, ['is_lead' => $lead]);

        return $desk;
    }

    private function form(Article $article, array $extra = []): array
    {
        // $extra first: with "+" the left-hand keys win.
        return $extra + ['category_id' => $article->category_id, 'title' => $article->title, 'excerpt' => $article->excerpt, 'body' => $article->body,
            'body_format' => $article->body_format ?? 'text', 'kind' => 'news', 'status' => 'draft', 'version' => $article->revision];
    }

    public function test_role_matrix_matches_the_plan(): void
    {
        $this->assertTrue(Role::EditorInChief->can('articles.publish'));
        $this->assertTrue(Role::ManagingEditor->can('newsroom.manage'));
        $this->assertFalse(Role::EditorInChief->can('integrations.manage'));
        $this->assertTrue(Role::Correspondent->can('articles.create'));
        $this->assertFalse(Role::Correspondent->can('articles.publish'));
        $this->assertTrue(Role::Contributor->can('articles.create'));
        $this->assertFalse(Role::Contributor->can('media.upload'));
        $this->assertTrue(Role::LegalReviewer->can('legal.review'));
        $this->assertFalse(Role::LegalReviewer->can('articles.create'));
        $this->assertTrue(Role::Moderator->can('comments.moderate'));
        $this->assertFalse(Role::Moderator->can('articles.library'));
        $this->assertTrue(Role::CommercialManager->can('ads.manage'));
        $this->assertFalse(Role::Editor->can('ads.manage'), 'editorial and commercial decisions stay separate');
        $this->assertTrue(Role::TechnicalAdmin->can('audit.view'));
        $this->assertFalse(Role::TechnicalAdmin->can('articles.create'));
        $this->assertFalse(Role::SectionEditor->can('articles.publish'));
        $this->assertTrue(Role::SectionEditor->canOnDesk('articles.publish'));
        foreach (Role::cases() as $role) {
            $this->assertNotSame('', $role->summary());
            $this->assertLessThanOrEqual(20, strlen($role->value), 'role values fit users.role (20 characters)');
        }
    }

    public function test_moderator_and_commercial_manager_reach_only_their_screens(): void
    {
        $moderator = $this->staff(Role::Moderator);
        $this->signIn($moderator)->get('/admin/comments')->assertOk();
        $this->signIn($moderator)->get('/admin/placements')->assertForbidden();
        $this->signIn($moderator)->get('/admin/articles/create')->assertForbidden();

        $commercial = $this->staff(Role::CommercialManager);
        $this->signIn($commercial)->get('/admin/placements')->assertOk();
        $this->signIn($commercial)->get('/admin/comments')->assertForbidden();
    }

    public function test_section_editor_approves_and_publishes_only_in_their_desk_sections(): void
    {
        config(['newsroom.independent_approval' => true]);
        $sectionEditor = $this->staff(Role::SectionEditor);
        $this->deskFor($sectionEditor, 'politics');
        $author = $this->staff(Role::Author);
        $ours = $this->article($author, $this->category('politics'), ['status' => 'review', 'title' => 'Senate story']);
        $theirs = $this->article($author, $this->category('business'), ['status' => 'review', 'title' => 'Markets story']);

        $this->signIn($sectionEditor)->post("/admin/articles/{$ours->id}/review", ['decision' => 'approved', 'version' => $ours->revision])->assertSessionHasNoErrors();
        $this->assertTrue(ArticleApproval::query()->where('article_id', $ours->id)->where('user_id', $sectionEditor->id)->exists());
        $this->signIn($sectionEditor)->post("/admin/articles/{$theirs->id}/review", ['decision' => 'approved', 'version' => $theirs->revision])->assertForbidden();

        $ours->refresh();
        $this->signIn($sectionEditor)->put("/admin/articles/{$ours->id}", $this->form($ours, ['status' => 'published']))->assertSessionHasNoErrors();
        $this->assertSame('published', $ours->fresh()->status->value);

        $this->signIn($sectionEditor)->put("/admin/articles/{$theirs->id}", $this->form($theirs, ['status' => 'published']))->assertForbidden();
        $this->assertSame('review', $theirs->fresh()->status->value);
    }

    public function test_section_editor_cannot_move_a_story_out_of_their_sections_and_publish_it(): void
    {
        config(['newsroom.independent_approval' => false]);
        $sectionEditor = $this->staff(Role::SectionEditor);
        $this->deskFor($sectionEditor, 'politics');
        $story = $this->article($sectionEditor, $this->category('politics'), ['title' => 'Senate story']);

        $this->signIn($sectionEditor)->put("/admin/articles/{$story->id}", $this->form($story, ['status' => 'published', 'category_id' => $this->category('business')->id]))
            ->assertSessionHasErrors('status');
        $this->assertSame('draft', $story->fresh()->status->value);

        // In their own section, single-editor mode lets them publish directly.
        $this->signIn($sectionEditor)->put("/admin/articles/{$story->id}", $this->form($story, ['status' => 'published']))->assertSessionHasNoErrors();
        $this->assertSame('published', $story->fresh()->status->value);
    }

    public function test_section_editor_without_a_desk_cannot_publish(): void
    {
        config(['newsroom.independent_approval' => false]);
        $sectionEditor = $this->staff(Role::SectionEditor);
        $story = $this->article($sectionEditor, $this->category('politics'));

        $this->signIn($sectionEditor)->put("/admin/articles/{$story->id}", $this->form($story, ['status' => 'published']))->assertSessionHasErrors('status');
    }

    public function test_editors_manage_desks_and_section_editors_only_see_them(): void
    {
        $editor = $this->staff(Role::EditorInChief);
        $reporter = $this->staff(Role::Correspondent);
        $politics = $this->category('politics');

        $this->signIn($editor)->post('/admin/desks', ['name' => 'Politics desk', 'categories' => [$politics->id], 'members' => [$reporter->id], 'leads' => []])
            ->assertSessionHasNoErrors();
        $desk = Desk::query()->firstOrFail();
        $this->assertSame('politics-desk', $desk->slug);
        $this->assertSame([$politics->id], $desk->categories()->pluck('categories.id')->all());
        $this->signIn($editor)->get('/admin/desks')->assertOk()->assertSee('Politics desk')->assertSee($reporter->name);

        $sectionEditor = $this->staff(Role::SectionEditor);
        $this->deskFor($sectionEditor, 'business');
        $this->signIn($sectionEditor)->get('/admin/desks')->assertOk()->assertDontSee('New desk');
        $this->signIn($sectionEditor)->post('/admin/desks', ['name' => 'Mine'])->assertForbidden();
        $this->signIn($reporter)->get('/admin/desks')->assertForbidden();
    }

    public function test_editor_assigns_work_and_the_assignee_is_emailed(): void
    {
        Mail::fake();
        $editor = $this->staff(Role::Editor);
        $reporter = $this->staff(Role::Author);

        $this->signIn($editor)->post('/admin/assignments', ['title' => 'Cover the INEC briefing', 'type' => 'story', 'priority' => 'high',
            'assignee_id' => $reporter->id, 'due_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();

        $assignment = Assignment::query()->firstOrFail();
        $this->assertSame('open', $assignment->status);
        $this->assertSame($editor->id, (int) $assignment->assigned_by);
        Mail::assertQueued(AssignmentNotice::class, fn ($mail) => $mail->hasTo($reporter->email));
        $this->signIn($reporter)->get('/admin/assignments')->assertOk()->assertSee('Cover the INEC briefing');
        $this->signIn($reporter)->get('/admin')->assertOk()->assertSee('My assignments')->assertSee('Cover the INEC briefing');
        $this->signIn($reporter)->get('/admin/calendar')->assertOk()->assertSee('Cover the INEC briefing');
    }

    public function test_journalists_see_only_their_own_assignments_and_cannot_create(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->staff(Role::Author);
        $b = $this->staff(Role::Author);
        Assignment::create(['title' => 'Job for A', 'type' => 'story', 'priority' => 'normal', 'assignee_id' => $a->id, 'assigned_by' => $editor->id]);
        Assignment::create(['title' => 'Job for B', 'type' => 'story', 'priority' => 'normal', 'assignee_id' => $b->id, 'assigned_by' => $editor->id]);

        $this->signIn($a)->get('/admin/assignments?show=all')->assertOk()->assertSee('Job for A')->assertDontSee('Job for B')->assertDontSee('New assignment');
        $this->signIn($a)->post('/admin/assignments', ['title' => 'Self', 'type' => 'story', 'priority' => 'normal'])->assertForbidden();
    }

    public function test_section_editor_assigns_only_on_their_own_desk(): void
    {
        $sectionEditor = $this->staff(Role::SectionEditor);
        $own = $this->deskFor($sectionEditor, 'politics');
        $other = Desk::create(['name' => 'Business desk', 'slug' => 'business-desk']);

        $this->signIn($sectionEditor)->post('/admin/assignments', ['title' => 'Ours', 'type' => 'story', 'priority' => 'normal', 'desk_id' => $own->id])->assertSessionHasNoErrors();
        $this->signIn($sectionEditor)->post('/admin/assignments', ['title' => 'Theirs', 'type' => 'story', 'priority' => 'normal', 'desk_id' => $other->id])->assertForbidden();
        $this->signIn($sectionEditor)->post('/admin/assignments', ['title' => 'Nowhere', 'type' => 'story', 'priority' => 'normal'])->assertForbidden();
        $this->assertSame(['Ours'], Assignment::query()->pluck('title')->all());
    }

    public function test_assignee_moves_work_along_but_only_editors_cancel(): void
    {
        $editor = $this->staff(Role::Editor);
        $reporter = $this->staff(Role::Author);
        $job = Assignment::create(['title' => 'Job', 'type' => 'story', 'priority' => 'normal', 'assignee_id' => $reporter->id, 'assigned_by' => $editor->id]);

        $this->signIn($reporter)->post("/admin/assignments/{$job->id}/status", ['status' => 'filed', 'outcome' => 'Filed 600 words'])->assertSessionHasNoErrors();
        $this->assertSame('filed', $job->fresh()->status);
        $this->signIn($reporter)->post("/admin/assignments/{$job->id}/status", ['status' => 'cancelled'])->assertSessionHasErrors('status');

        $stranger = $this->staff(Role::Author);
        $this->signIn($stranger)->post("/admin/assignments/{$job->id}/status", ['status' => 'done'])->assertForbidden();

        $this->signIn($editor)->post("/admin/assignments/{$job->id}/status", ['status' => 'done'])->assertSessionHasNoErrors();
        $this->assertNotNull($job->fresh()->completed_at);
    }

    public function test_closed_assignments_are_reopened_only_by_editors(): void
    {
        $editor = $this->staff(Role::Editor);
        $reporter = $this->staff(Role::Author);
        $job = Assignment::create(['title' => 'Job', 'type' => 'story', 'priority' => 'normal', 'assignee_id' => $reporter->id, 'assigned_by' => $editor->id, 'status' => 'done', 'outcome' => 'Signed off']);

        $this->signIn($reporter)->post("/admin/assignments/{$job->id}/status", ['status' => 'in_progress', 'outcome' => 'Rewritten'])->assertSessionHasErrors('status');
        $this->assertSame('Signed off', $job->fresh()->outcome);
        $this->signIn($editor)->post("/admin/assignments/{$job->id}/status", ['status' => 'in_progress'])->assertSessionHasNoErrors();
    }

    public function test_section_editor_cannot_move_a_colleagues_story_out_of_their_sections(): void
    {
        $sectionEditor = $this->staff(Role::SectionEditor);
        $this->deskFor($sectionEditor, 'politics');
        $author = $this->staff(Role::Author);
        $story = $this->article($author, $this->category('politics'), ['status' => 'review', 'title' => 'Senate story']);

        $this->signIn($sectionEditor)->put("/admin/articles/{$story->id}", $this->form($story, ['status' => 'review', 'category_id' => $this->category('business')->id]))
            ->assertSessionHasErrors('category_id');
        $this->assertSame($this->category('politics')->id, (int) $story->fresh()->category_id);

        // Their own story, or a move within their desks, is fine.
        $elections = $this->category('elections');
        \App\Models\Desk::query()->firstOrFail()->categories()->attach($elections->id);
        $sectionEditor = $sectionEditor->fresh(); // a new request loads the user (and their desks) again
        $this->signIn($sectionEditor)->put("/admin/articles/{$story->id}", $this->form($story, ['status' => 'review', 'category_id' => $elections->id]))->assertSessionHasNoErrors();
    }

    public function test_legal_review_needs_a_legal_reviewer_and_an_outcome(): void
    {
        $editor = $this->staff(Role::Editor);
        $lawyer = $this->staff(Role::LegalReviewer);
        $job = Assignment::create(['title' => 'Check defamation risk', 'type' => 'legal_review', 'priority' => 'high', 'assignee_id' => $lawyer->id, 'assigned_by' => $editor->id]);

        $this->signIn($editor)->post("/admin/assignments/{$job->id}/status", ['status' => 'done', 'outcome' => 'Looks fine'])->assertSessionHasErrors('status');
        $this->signIn($lawyer)->post("/admin/assignments/{$job->id}/status", ['status' => 'done'])->assertSessionHasErrors('outcome');
        $this->signIn($lawyer)->post("/admin/assignments/{$job->id}/status", ['status' => 'done', 'outcome' => 'Cleared: claims sourced to court documents.'])->assertSessionHasNoErrors();
        $this->assertSame('done', $job->fresh()->status);
    }

    public function test_staff_page_lists_the_new_roles(): void
    {
        $this->signIn($this->staff(Role::Owner))->get('/admin/staff')->assertOk()
            ->assertSee('Editor-in-Chief')->assertSee('Section editor')->assertSee('Legal reviewer')->assertSee('What each role can do');
    }
}
