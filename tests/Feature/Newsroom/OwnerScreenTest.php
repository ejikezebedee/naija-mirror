<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Newsroom\NewsroomDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's screen (permission newsroom.ai_manage), the reading endpoints (GET /status, GET /stories) and the reader
 * notice. SIMULATION: source reachability is answered by Http::fake.
 */
class OwnerScreenTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    public function test_only_owner_and_administrator_see_and_use_the_screen(): void
    {
        foreach ([Role::Editor, Role::Author, Role::FactChecker] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.newsroom-desk.index'))->assertForbidden();
        }
        $this->signIn($this->staff(Role::Editor))->put(route('admin.newsroom-desk.settings'), ['enabled' => '0', 'daily_limit' => 5, 'gap_seconds' => 0])->assertForbidden();
        $this->assertTrue(app(NewsroomDesk::class)->enabled());

        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.newsroom-desk.index'))->assertOk()
            ->assertSee('Automated newsroom')->assertSee('research-pc')->assertDontSee($this->researchSecret);
    }

    public function test_owner_changes_settings_pauses_resume_and_unpublishes(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put(route('admin.newsroom-desk.settings'), ['daily_limit' => 10, 'gap_seconds' => 300])->assertRedirect();
        $desk = app(NewsroomDesk::class);
        $this->assertFalse($desk->enabled(), 'an unticked switch turns publishing off');
        $this->assertSame(10, $desk->dailyLimit());
        $this->assertSame(300, $desk->gapSeconds());
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.settings_updated')->exists());
        $this->put(route('admin.newsroom-desk.settings'), ['enabled' => '1', 'daily_limit' => 0, 'gap_seconds' => 0])->assertSessionHasErrors('daily_limit');

        $this->put(route('admin.newsroom-desk.settings'), ['enabled' => '1', 'daily_limit' => 30, 'gap_seconds' => 0]);
        $id = $this->verifiedPackage();
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));

        $desk->pause('checking a complaint');
        $this->get(route('admin.newsroom-desk.index'))->assertOk()->assertSee('checking a complaint');
        $this->post(route('admin.newsroom-desk.resume'))->assertRedirect();
        $this->assertNull($desk->pausedReason());

        $this->post(route('admin.newsroom-desk.unpublish', $article))->assertRedirect();
        $this->assertSame('archived', $article->fresh()->status->value);
        $this->get('/news/'.$article->slug)->assertStatus(410);

        // Human stories cannot be unpublished from this screen.
        $human = $this->published($this->staff(Role::Author));
        $this->post(route('admin.newsroom-desk.unpublish', $human))->assertForbidden();
        $this->assertSame('published', $human->fresh()->status->value);
    }

    public function test_stories_endpoint_lists_recent_public_stories_and_the_desk_s_own(): void
    {
        $public = $this->published($this->staff(), null, ['slug' => 'public-story']);
        $draft = $this->article($this->staff(), null, ['slug' => 'someone-s-draft']);
        $id = $this->verifiedPackage();
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk();

        $stories = collect($this->api('GET', '/stories?since='.urlencode(now()->subDay()->toIso8601String()), [], $this->researchSecret)->assertOk()->json('stories'));
        $this->assertTrue($stories->contains('id', $public->id));
        $this->assertFalse($stories->contains('id', $draft->id), 'other people\'s drafts are not exposed');
        $own = $stories->firstWhere('ai_generated', true);
        $this->assertContains('https://nbs.gov.ng/news/inflation-november', $own['source_urls']);

        $this->api('GET', '/stories?since=not-a-date', [], $this->researchSecret)->assertStatus(422);
    }

    public function test_stories_endpoint_filters_ai_stories(): void
    {
        $human = $this->published($this->staff(), null, ['slug' => 'human-story']);
        $id = $this->verifiedPackage();
        $ai = $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id');

        $only = collect($this->api('GET', '/stories?ai=1', [], $this->researchSecret)->assertOk()->json('stories'));
        $this->assertSame([$ai], $only->pluck('id')->all());
        $none = collect($this->api('GET', '/stories?ai=0', [], $this->researchSecret)->assertOk()->json('stories'));
        $this->assertSame([$human->id], $none->pluck('id')->all());
        $this->assertCount(2, $this->api('GET', '/stories', [], $this->researchSecret)->assertOk()->json('stories'));
        $this->api('GET', '/stories?ai=maybe', [], $this->researchSecret)->assertStatus(422);
    }

    public function test_reader_notice_mentions_staff_edits(): void
    {
        $id = $this->verifiedPackage();
        $article = Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        // Owner decision of 2026-12-13: readers see no "written by AI" wording; the error-report line stays.
        $this->get(route('article', $article->slug))->assertDontSee('written by AI')->assertSee('Spotted an error?')->assertDontSee('later edited by our staff');

        $human = $this->published($this->staff(), null, ['slug' => 'human-story']);
        $this->get(route('article', $human->slug))->assertOk()->assertDontSee('written by AI');

        $editor = $this->staff(Role::Editor);
        $this->signIn($editor);
        $workflow = app(ArticleWorkflow::class);
        // A status-only change by a person (featuring the story) is not an edit of what readers read.
        $input = $workflow->currentInput($article);
        $input['featured'] = true;
        $article = $workflow->update($editor, $article, $input, $article->revision);
        $this->get(route('article', $article->slug))->assertDontSee('written by AI')->assertDontSee('later edited by our staff');

        $input = $workflow->currentInput($article);
        $input['excerpt'] = $input['excerpt'].' Updated.';
        $workflow->update($editor, $article, $input, $article->revision);
        $this->get(route('article', $article->slug))->assertSee('This story was later edited by our staff.');
    }
}
