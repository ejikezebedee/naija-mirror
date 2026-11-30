<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The original foundation's seven checks, kept and adapted to the v2 workflow. */
class PublishingTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_newsroom_or_drafts(): void
    {
        $a = $this->article($this->staff(Role::Owner));
        $this->get('/admin')->assertRedirect('/login');
        $this->get($a->url())->assertNotFound();
        $this->get('/admin/articles/'.$a->id.'/preview')->assertRedirect('/login');
    }

    public function test_reader_cannot_edit(): void
    {
        $reader = $this->staff(Role::Owner);
        $reader->forceFill(['role' => 'reader'])->save();
        $this->signIn($reader->fresh())->get('/admin')->assertForbidden();
    }

    public function test_scheduled_article_visibility_and_request_counts(): void
    {
        $a = $this->article($this->staff(), null, ['status' => 'scheduled', 'publish_at' => now()->addHour()]);
        $this->get($a->url())->assertNotFound();
        $this->travel(2)->hours();
        $this->get($a->url())->assertOk()->assertSee('Example article');
        $this->assertDatabaseHas('article_views', ['article_id' => $a->id, 'views' => 1]);
    }

    public function test_indexable_sitemap_excludes_drafts_and_noindex(): void
    {
        config(['site.indexable' => true]);
        $u = $this->staff();
        $this->published($u, null, ['slug' => 'public-story']);
        $this->article($u, null, ['slug' => 'draft-story']);
        $this->published($u, null, ['indexable' => false, 'slug' => 'private-index']);

        $this->get('/sitemap.xml')->assertOk()->assertSee('articles-0.xml');
        $this->get('/sitemaps/articles-0.xml')->assertOk()->assertSee('public-story')->assertDontSee('draft-story')->assertDontSee('private-index');
    }

    public function test_development_robots_blocks_indexing(): void
    {
        $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /');
    }

    public function test_staff_write_audit_and_revision_and_conflict(): void
    {
        $u = $this->staff(Role::Owner);
        $c = $this->category();
        $d = ['title' => 'New headline', 'excerpt' => 'Excerpt', 'body' => 'Body text', 'body_format' => 'markdown', 'category_id' => $c->id, 'status' => 'draft', 'kind' => 'analysis', 'indexable' => 1];

        $this->signIn($u)->post('/admin/articles', $d)->assertRedirect();
        $a = Article::firstOrFail();
        $this->assertDatabaseHas('audit_logs', ['event' => 'article.created']);
        $this->assertDatabaseCount('article_revisions', 1);

        $this->put('/admin/articles/'.$a->id, $d + ['version' => 1])->assertRedirect();
        $this->assertDatabaseCount('article_revisions', 2);

        // A second save based on the stale revision is rejected.
        $this->put('/admin/articles/'.$a->id, $d + ['version' => 1, 'title' => 'Stale edit'])->assertSessionHasErrors('title');
        $this->assertSame('New headline', $a->fresh()->title);
    }

    public function test_text_is_escaped(): void
    {
        $a = $this->published($this->staff(), null, ['body' => '<script>alert(1)</script>']);
        $this->get($a->url())->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }
}
