<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Correction;
use App\Models\User;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Newsroom\NewsroomAccount;
use App\Services\Newsroom\NewsroomDesk;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * The system identity (role ai_desk, users.is_system): least privilege, no sign-in, own stories only, corrections,
 * unpublish and restore through the API, and the account command with its guarded conversion of an existing editor.
 * SIMULATION: source reachability is answered by Http::fake.
 */
class SystemAccountTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    public function test_the_system_role_holds_only_what_it_needs(): void
    {
        $role = Role::AiDesk;
        foreach (['articles.create', 'media.upload', 'newsroom.ai_publish'] as $ability) {
            $this->assertTrue($role->can($ability), $ability);
        }
        foreach (['newsroom.access', 'articles.edit-any', 'articles.approve', 'articles.publish', 'articles.library', 'media.approve', 'newsroom.manage',
            'newsroom.ai_manage', 'staff.manage', 'settings.manage', 'ads.manage', 'newsletter.send', 'audience.manage', 'integrations.manage', 'audit.view'] as $ability) {
            $this->assertFalse($role->can($ability), $ability);
        }
        $this->assertNotContains(Role::AiDesk, Role::assignableBy(Role::Owner));
        $this->assertNotContains(Role::AiDesk, Role::assignableBy(Role::Administrator));
        $this->assertTrue($this->desk->is_system);
        $this->assertSame('The Naija Mirror Newsroom', $this->desk->name);
    }

    public function test_the_system_account_cannot_sign_in_by_any_path(): void
    {
        $this->desk->forceFill(['password' => 'a-known-password-for-the-test'])->save();
        $this->post(route('login'), ['email' => $this->desk->email, 'password' => 'a-known-password-for-the-test'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertTrue(AuditLog::query()->where('event', 'auth.failed')->exists());

        // Even a session forged for it is ended at once.
        $this->actingAs($this->desk)->withSession(['auth.epoch' => $this->desk->session_epoch])->get(route('admin.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        // The staff screen never lists it.
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.staff'))->assertOk()->assertDontSee('newsroom@system.invalid');
    }

    public function test_the_system_account_cannot_change_a_person_s_story(): void
    {
        $human = $this->published($this->staff(Role::Author));
        $workflow = app(ArticleWorkflow::class);

        $this->assertFalse(Gate::forUser($this->desk)->allows('update', $human));
        $this->assertFalse(Gate::forUser($this->desk)->allows('manageCorrections', $human));
        try {
            $workflow->update($this->desk, $human, ['status' => 'archived'] + $workflow->currentInput($human), $human->revision);
            $this->fail('The system account changed a person\'s story.');
        } catch (AuthorizationException) {
            $this->assertSame('published', $human->fresh()->status->value);
        }

        foreach (['/stories/'.$human->id.'/corrections' => ['type' => 'correction', 'note' => 'An injected correction note.'],
            '/stories/'.$human->id.'/unpublish' => ['reason' => 'An injected reason to unpublish.'],
            '/stories/'.$human->id.'/restore' => ['revision_id' => 1]] as $path => $data) {
            $this->api('POST', $path, $data, $this->publishSecret)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        }
        $this->assertSame(3, AuditLog::query()->where('event', 'newsroom.forbidden')->count());
        $this->assertSame(0, Correction::query()->count());
    }

    public function test_corrections_unpublish_and_restore_of_its_own_story(): void
    {
        $id = $this->verifiedPackage();
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();

        // Restore: roll back to the first snapshot, as a new revision (status and address unchanged). Done before the
        // correction: since PR 79 (PR79-4) a restore may not go back past the story's latest correction
        // (DeskSwitchCorrectionsTest covers that refusal).
        $restored = $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)->assertOk();
        $this->assertGreaterThan($article->revision, $restored->json('article.revision'));
        $this->assertSame('published', $restored->json('article.status'));
        $this->assertTrue(AuditLog::query()->where('event', 'article.restored')->exists());
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.restored')->exists());

        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'], $this->publishSecret)
            ->assertCreated()->assertJsonPath('correction.type', 'correction')->assertJsonPath('desk_paused', false);
        $this->assertSame(1, $article->corrections()->count());
        $this->get(route('article', $article->slug))->assertOk()->assertSee('An earlier version gave the wrong meeting day.');

        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'Duplicate of an earlier story.'], $this->publishSecret)
            ->assertOk()->assertJsonPath('article.status', 'archived')->assertJsonPath('desk_paused', false);
        $this->get('/news/'.$article->slug)->assertStatus(410);
        $log = AuditLog::query()->where('event', 'newsroom.unpublished')->firstOrFail();
        $this->assertSame('Duplicate of an earlier story.', $log->context['reason']);
        $this->assertSame((string) $this->publishToken->id, (string) $log->context['token']);
    }

    public function test_after_a_staff_content_edit_the_desk_may_correct_but_not_unpublish_or_restore(): void
    {
        $id = $this->verifiedPackage();
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        $firstRevision = $article->revisions()->orderBy('id')->firstOrFail();
        $editor = $this->staff(Role::Editor);
        $workflow = app(ArticleWorkflow::class);

        // A status-only change by a person (featuring the story) is not a content edit: the desk may still act.
        $input = $workflow->currentInput($article);
        $input['featured'] = true;
        $article = $workflow->update($editor, $article, $input, $article->revision);
        $this->assertFalse($article->editedByStaff());
        $this->api('POST', '/stories/'.$article->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)->assertOk();

        // A content edit by a person stops it.
        $article->refresh();
        $input = $workflow->currentInput($article);
        $input['body'] = $input['body']."\n\nAn editor added this paragraph.";
        $article = $workflow->update($editor, $article, $input, $article->revision);
        $this->assertTrue($article->editedByStaff());
        foreach (['/restore' => ['revision_id' => $firstRevision->id], '/unpublish' => ['reason' => 'Duplicate of an earlier story.']] as $path => $data) {
            $this->api('POST', '/stories/'.$article->id.$path, $data, $this->publishSecret)->assertForbidden()->assertJsonPath('error.code', 'staff_edited');
        }
        $this->assertSame(2, AuditLog::query()->where('event', 'newsroom.forbidden')->get()->filter(fn ($log) => ($log->context['reason'] ?? null) === 'staff_edited')->count());
        $this->assertSame('published', $article->fresh()?->status->value);
        $this->api('POST', '/stories/'.$article->id.'/corrections', ['type' => 'clarification', 'note' => 'The bank later clarified the date of the meeting.'], $this->publishSecret)->assertCreated();

        // The same rule in the workflow itself, for any caller acting as the desk.
        $desk = app(NewsroomAccount::class)->find();
        $this->assertNotNull($desk);
        try {
            $input = $workflow->currentInput($article->fresh());
            $input['status'] = 'archived';
            $workflow->update($desk, $article->fresh(), $input, (int) $article->fresh()?->revision);
            $this->fail('The desk changed a story a person had edited.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('has edited this story', $e->getMessage());
        }
        $this->expectException(AuthorizationException::class);
        $workflow->restore($desk, $article->fresh(), $firstRevision, (int) $article->fresh()?->revision);
    }

    public function test_sources_and_live_updates_added_by_staff_count_as_content_edits(): void
    {
        $id = $this->verifiedPackage();
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        $this->assertFalse($article->editedByStaff());
        app(ArticleWorkflow::class)->snapshot($this->staff(Role::Editor), $article, 'source_added');
        $this->assertTrue($article->editedByStaff());
    }

    public function test_a_retraction_of_an_ai_story_pauses_the_desk(): void
    {
        $id = $this->verifiedPackage();
        $article = $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article');

        $this->api('POST', '/stories/'.$article['id'].'/unpublish', ['reason' => 'The figures were wrong; story retracted.', 'retraction' => true], $this->publishSecret)
            ->assertOk()->assertJsonPath('desk_paused', true);
        $this->assertStringContainsString('retraction published on AI story #'.$article['id'], (string) app(NewsroomDesk::class)->pausedReason());
        $this->assertSame('retraction', Correction::query()->firstOrFail()->type);

        // A retraction posted by an editor on the newsroom screen pauses it too (model hook), human stories do not.
        app(NewsroomDesk::class)->resume();
        $editor = $this->staff();
        Correction::query()->create(['article_id' => $this->published($editor)->id, 'user_id' => $editor->id, 'type' => 'retraction', 'note' => 'Human story retracted.', 'published_at' => now()]);
        $this->assertNull(app(NewsroomDesk::class)->pausedReason());
    }

    public function test_the_account_command_is_idempotent(): void
    {
        $this->artisan('newsroom:account')->assertSuccessful();
        $this->artisan('newsroom:account')->assertSuccessful();
        $this->assertSame(1, User::query()->where('is_system', true)->count());
    }

    public function test_guarded_conversion_of_the_old_newsroom_editor(): void
    {
        // The production situation: no system account yet, and an editor named like the newsroom that wrote stories.
        $this->desk->delete();
        $editor = $this->staff(Role::Editor, ['name' => 'The Naija Mirror Newsroom']);
        $stories = [$this->published($editor, null, ['slug' => 'old-one']), $this->published($editor, null, ['slug' => 'old-two'])];
        $someoneElse = $this->staff(Role::Editor, ['name' => 'Ada Editor']);

        $this->artisan('newsroom:account', ['--convert' => $someoneElse->id])->assertFailed();
        $this->artisan('newsroom:account', ['--convert' => $editor->id])->expectsOutputToContain('2 story(ies)')->assertSuccessful();
        $this->assertSame('editor', $editor->fresh()->role->value, 'nothing changes without --confirm');

        $this->artisan('newsroom:account', ['--convert' => $editor->id, '--confirm' => true])->assertSuccessful();
        $converted = $editor->fresh();
        $this->assertSame(Role::AiDesk, $converted->role);
        $this->assertTrue($converted->is_system);
        $this->assertSame($editor->session_epoch + 1, $converted->session_epoch);
        foreach ($stories as $story) {
            $fresh = $story->fresh();
            $this->assertTrue($fresh->ai_generated);
            $this->assertSame($story->revision + 1, $fresh->revision);
            $this->assertTrue($fresh->revisions()->where('event', 'marked_ai_generated')->exists());
        }
        $this->assertSame($converted->id, app(NewsroomAccount::class)->find()?->id);
        $this->assertSame(2, AuditLog::query()->where('event', 'article.marked_ai_generated')->count());

        // Running it again changes nothing more.
        Artisan::call('newsroom:account', ['--convert' => $editor->id, '--confirm' => true]);
        $this->assertSame(2, AuditLog::query()->where('event', 'article.marked_ai_generated')->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'newsroom.account_converted')->count());

        // And it can no longer sign in.
        $this->post(route('login'), ['email' => $converted->email, 'password' => 'a-long-test-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
    public function test_before_rollback_gives_a_converted_editor_its_role_back_and_the_conversion_can_be_redone(): void
    {
        $this->desk->delete();
        $editor = $this->staff(Role::Editor, ['name' => 'The Naija Mirror Newsroom']);
        $story = $this->published($editor, null, ['slug' => 'old-story']);
        $this->artisan('newsroom:account', ['--convert' => $editor->id, '--confirm' => true])->assertSuccessful();
        $converted = AuditLog::query()->where('event', 'newsroom.account_converted')->sole();
        $this->assertNull($converted->user_id, 'the owner\'s console action, not the account\'s own');
        $this->assertSame('console', $converted->context['by']);

        // A legacy story never went through the gates: readers are not told it was "checked automatically" (R2-70), and
        // since the owner decision of 2026-12-13 they see no AI wording at all.
        $page = $this->get(route('article', $story->fresh()->slug))->assertOk()->getContent();
        $this->assertStringNotContainsString('help of AI', $page);
        $this->assertStringNotContainsString('checked automatically', $page);

        // Report only, then release: no users row keeps the role an older image cannot read.
        $this->artisan('newsroom:before-rollback')->expectsOutputToContain('ai_desk -> editor')->assertSuccessful();
        $this->assertSame('ai_desk', DB::table('users')->where('id', $editor->id)->value('role'));
        $this->artisan('newsroom:before-rollback', ['--confirm' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('users')->where('role', 'ai_desk')->count());
        $this->assertSame('editor', DB::table('users')->where('id', $editor->id)->value('role'));
        $this->assertFalse((bool) DB::table('users')->where('id', $editor->id)->value('is_system'));
        $this->assertNull(AuditLog::query()->where('event', 'newsroom.account_released')->sole()->user_id);
        // The API stops: no system account.
        $this->api('GET', '/status', [], $this->researchSecret)->assertStatus(503)->assertJsonPath('error.code', 'no_account');

        // Not rolled back after all: convert again.
        $this->artisan('newsroom:account', ['--convert' => $editor->id, '--confirm' => true])->assertSuccessful();
        $this->assertSame(Role::AiDesk, $editor->fresh()->role);
        $this->api('GET', '/status', [], $this->researchSecret)->assertOk();
    }

    public function test_before_rollback_switches_a_created_account_off_and_newsroom_account_takes_it_back(): void
    {
        $this->artisan('newsroom:before-rollback', ['--confirm' => true])->expectsOutputToContain('ai_desk -> reader')->assertSuccessful();
        $row = DB::table('users')->where('id', $this->desk->id)->first();
        $this->assertSame('reader', $row->role);
        $this->assertFalse((bool) $row->is_active);
        $this->assertTrue((bool) $row->is_system, 'still a system account: it can never sign in');
        $this->assertSame(0, DB::table('users')->where('role', 'ai_desk')->count());
        $this->artisan('newsroom:before-rollback', ['--confirm' => true])->expectsOutputToContain('No account has the role ai_desk')->assertSuccessful();

        $this->artisan('newsroom:account')->assertSuccessful();
        $back = User::query()->findOrFail($this->desk->id);
        $this->assertSame(Role::AiDesk, $back->role);
        $this->assertTrue($back->is_active);
        $this->assertSame(1, User::query()->where('email', 'newsroom@system.invalid')->count());
        $this->api('GET', '/status', [], $this->researchSecret)->assertOk();
    }
}
