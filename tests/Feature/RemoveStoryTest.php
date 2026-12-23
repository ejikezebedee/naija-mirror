<?php

namespace Tests\Feature;

use App\Enums\ArticleStatus;
use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Remove from site" and "Bring back" on the list of articles and on the story's own page. */
class RemoveStoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_story_is_removed_and_brought_back_with_its_own_date(): void
    {
        config(['newsroom.independent_approval' => false]); // as on the site: its owner publishes alone
        $owner = $this->staff(Role::Owner);
        $story = $this->published($owner, null, ['title' => 'A story nobody wants', 'publish_at' => now()->subDays(3)->startOfSecond(), 'first_published_at' => now()->subDays(3)->startOfSecond()]);
        $url = $story->url();
        $this->get($url)->assertOk();

        $this->signIn($owner)->post('/admin/articles/'.$story->id.'/remove')->assertRedirect()->assertSessionHas('message', 'Removed from the site: “A story nobody wants”. You can bring it back at any time.');
        $this->assertSame(ArticleStatus::Archived, $story->fresh()->status);
        $this->get($url)->assertStatus(410);
        $this->get('/')->assertDontSee('A story nobody wants');

        $this->post('/admin/articles/'.$story->id.'/bring-back')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(ArticleStatus::Published, $story->fresh()->status);
        $this->assertTrue($story->publish_at->equalTo($story->fresh()->publish_at), 'an old story does not come back as new');
        $this->get($url)->assertOk();
        $this->assertDatabaseHas('article_revisions', ['article_id' => $story->id, 'event' => 'removed_from_site']);
        $this->assertDatabaseHas('article_revisions', ['article_id' => $story->id, 'event' => 'brought_back']);
    }

    public function test_the_buttons_ask_first_and_fit_the_state_of_the_story(): void
    {
        $owner = $this->staff(Role::Owner);
        $live = $this->published($owner);
        $gone = $this->published($owner, null, ['status' => 'archived']);
        $draft = $this->article($owner);
        $this->signIn($owner);
        foreach (['/admin/articles', null] as $page) {
            $html = fn ($a) => $this->get($page ?? '/admin/articles/'.$a->id.'/edit')->assertOk()->getContent();
            $this->assertStringContainsString('Yes, remove it', $html($live));
            $this->assertStringContainsString('action="'.route('admin.articles.remove', $live).'"', $html($live));
            $this->assertStringContainsString('action="'.route('admin.articles.bring-back', $gone).'"', $html($gone));
            $this->assertStringNotContainsString('action="'.route('admin.articles.remove', $gone).'"', $html($gone));
            $this->assertStringNotContainsString('action="'.route('admin.articles.remove', $draft).'"', $html($draft));
            $this->assertStringNotContainsString('action="'.route('admin.articles.bring-back', $draft).'"', $html($draft));
        }
        // The buttons on the list belong to forms of their own, so they never send the bulk form around them.
        $list = $this->get('/admin/articles')->getContent();
        $bulk = substr($list, (int) strpos($list, 'id="bulk-form"'), (int) strpos($list, '</form>', (int) strpos($list, 'id="bulk-form"')) - (int) strpos($list, 'id="bulk-form"'));
        $this->assertStringNotContainsString('<form', $bulk);
        $this->assertStringContainsString('form="remove-'.$live->id.'"', $bulk);
    }

    public function test_only_editors_may_remove_or_bring_back(): void
    {
        $author = $this->staff(Role::Author);
        $live = $this->published($author);
        $gone = $this->published($author, null, ['status' => 'archived']);
        $this->post('/admin/articles/'.$live->id.'/remove')->assertRedirect(); // nobody signed in: to the sign-in page
        $this->signIn($author);
        $this->assertStringNotContainsString('Yes, remove it', $this->get('/admin/articles')->assertOk()->getContent());
        $this->post('/admin/articles/'.$live->id.'/remove')->assertForbidden();
        $this->post('/admin/articles/'.$gone->id.'/bring-back')->assertForbidden();
        $this->assertSame([ArticleStatus::Published, ArticleStatus::Archived], [$live->fresh()->status, $gone->fresh()->status]);
    }

    public function test_where_two_people_must_agree_bringing_back_needs_that_too(): void
    {
        config(['newsroom.independent_approval' => true]);
        $owner = $this->staff(Role::Owner);
        $gone = $this->published($owner, null, ['status' => 'archived']);
        $this->signIn($owner)->post('/admin/articles/'.$gone->id.'/bring-back')->assertSessionHasErrors('status');
        $this->assertSame(ArticleStatus::Archived, $gone->fresh()->status);
    }

    public function test_a_draft_is_neither_removed_nor_put_on_the_site(): void
    {
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner);
        $never = $this->article($owner, null, ['status' => 'archived']);
        $this->signIn($owner);
        $this->post('/admin/articles/'.$draft->id.'/remove')->assertRedirect()->assertSessionHas('message', 'That story is not on the site.');
        $this->post('/admin/articles/'.$never->id.'/bring-back')->assertRedirect()->assertSessionHas('message', 'That story was not removed from the site.');
        $this->assertSame([ArticleStatus::Draft, ArticleStatus::Archived], [$draft->fresh()->status, $never->fresh()->status]);
    }
}
