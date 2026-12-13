<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Assignment;
use App\Models\PublicProject;
use App\Notifications\NewsroomNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Public read-only API v1 and the newsroom notification centre. */
class ApiAndNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_lists_only_published_summaries(): void
    {
        $editor = $this->staff(Role::Editor);
        $politics = $this->category('politics');
        $this->published($editor, $politics, ['slug' => 'budget-passes', 'title' => 'Budget passes', 'body' => 'FULL SECRET BODY TEXT']);
        $this->article($editor, $politics, ['slug' => 'draft-story', 'title' => 'Draft story']);

        $json = $this->getJson('/api/v1/articles')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->json();
        $this->assertSame(['budget-passes'], array_column($json['data'], 'slug'));
        $this->assertSame(1, $json['meta']['total']);
        $this->assertArrayNotHasKey('body', $json['data'][0]);
        $this->assertStringNotContainsString('FULL SECRET BODY TEXT', json_encode($json));
        $this->assertSame('politics', $json['data'][0]['section']['slug']);

        $this->getJson('/api/v1/articles/budget-passes')->assertOk()->assertJsonPath('data.title', 'Budget passes');
        $this->getJson('/api/v1/articles/draft-story')->assertNotFound();
        $this->getJson('/api/v1/articles?section=business')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonFragment(['slug' => 'politics']);
        $this->getJson('/api/v1/openapi.json')->assertOk()->assertJsonPath('openapi', '3.1.0')->assertJsonPath('servers.0.url', url('/api/v1'));
        $this->get('/developers')->assertOk()->assertSee('Public API');
    }

    public function test_api_shows_only_verified_accountability_records(): void
    {
        $live = new PublicProject(['title' => 'Verified road', 'sector' => 'roads', 'state' => 'Lagos', 'project_status' => 'ongoing', 'budget_ngn' => 1000, 'official_url' => 'https://example.gov.ng',
            'amount_source_url' => 'https://example.gov.ng/budget.pdf']);
        $live->forceFill(['slug' => 'verified-road', 'status' => 'published', 'verified_at' => now(), 'published_at' => now()])->save();
        $draft = new PublicProject(['title' => 'Unverified clinic', 'sector' => 'health', 'state' => 'Kano', 'project_status' => 'announced']);
        $draft->forceFill(['slug' => 'unverified-clinic', 'status' => 'published'])->save();

        $data = $this->getJson('/api/v1/public-projects')->assertOk()->json('data');
        $this->assertSame(['Verified road'], array_column($data, 'title'));
        $this->assertSame(1000, $data[0]['budget_ngn']);
    }

    public function test_api_is_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/v1/categories')->assertOk();
        }
        $this->getJson('/api/v1/categories')->assertStatus(429);
    }

    public function test_review_requests_decisions_and_assignments_notify_the_right_people(): void
    {
        config(['newsroom.independent_approval' => true]);
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $outsider = $this->staff(Role::Analyst);
        $category = $this->category('politics');

        $this->signIn($author)->post('/admin/articles', ['category_id' => $category->id, 'title' => 'Senate story', 'excerpt' => 'Summary text',
            'body' => 'Body text', 'body_format' => 'markdown', 'kind' => 'news', 'status' => 'review'])->assertSessionHasNoErrors();
        $this->assertSame(1, $editor->notifications()->count());
        $this->assertStringContainsString('sent "Senate story" for review', $editor->notifications()->first()->data['title']);
        $this->assertSame(0, $outsider->notifications()->count());
        $this->assertSame(0, $author->notifications()->count());

        $article = \App\Models\Article::query()->firstOrFail();
        $this->signIn($editor)->post("/admin/articles/{$article->id}/review", ['decision' => 'approved', 'version' => $article->revision])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Approved: "Senate story"', $author->notifications()->first()->data['title']);

        $this->signIn($editor)->post('/admin/assignments', ['title' => 'Follow up the vote', 'type' => 'story', 'priority' => 'normal', 'assignee_id' => $author->id]);
        $this->assertSame(2, $author->notifications()->count());
        $this->assertNotNull(Assignment::query()->first());
    }

    public function test_notification_centre_opens_marks_read_and_stays_private(): void
    {
        $editor = $this->staff(Role::Editor);
        $other = $this->staff(Role::Editor);
        $editor->notify(new NewsroomNotice('complaint', 'New complaint NC-ABC123 (accuracy)', url('/admin/complaints')));
        $id = $editor->notifications()->first()->id;

        $this->signIn($editor)->get('/admin')->assertSee('Notifications: 1 new', false);
        $this->signIn($editor)->get('/admin/notifications')->assertOk()->assertSee('New complaint NC-ABC123');
        $this->signIn($other)->get('/admin/notifications/'.$id)->assertNotFound();
        $this->signIn($editor)->get('/admin/notifications/'.$id)->assertRedirect(url('/admin/complaints'));
        $this->assertNotNull($editor->notifications()->first()->read_at);
    }

    public function test_email_copies_only_for_those_who_opted_in(): void
    {
        Notification::fake();
        $quiet = $this->staff(Role::Editor);
        $emailed = $this->staff(Role::Editor);
        $this->signIn($emailed)->put('/admin/account', ['name' => $emailed->name, 'notify_by_email' => 1])->assertSessionHasNoErrors();

        app(\App\Services\NewsroomNotifier::class)->toAbility('complaints.manage', 'complaint', 'New complaint', url('/admin/complaints'));

        Notification::assertSentTo($quiet, NewsroomNotice::class, fn ($n, array $channels) => $channels === ['database']);
        Notification::assertSentTo($emailed->fresh(), NewsroomNotice::class, fn ($n, array $channels) => $channels === ['database', 'mail']);
    }
}
