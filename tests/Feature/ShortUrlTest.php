<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Support\ArticleSlug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Short article addresses (/news/<slug>), editable by editors, with old addresses forwarding. */
class ShortUrlTest extends TestCase
{
    use RefreshDatabase;

    private function input(array $extra = []): array
    {
        return ['category_id' => $this->category()->id, 'title' => '2027 Elections: Nigerian Opposition Parties Agree to Hold Joint Rallies, Strengthen Electoral Cooperation',
            'excerpt' => 'Short summary text', 'body' => 'Body text of the story.', 'body_format' => 'markdown', 'kind' => 'news', 'status' => 'draft'] + $extra;
    }

    public function test_automatic_slug_keeps_the_first_meaningful_words_within_sixty_characters(): void
    {
        $slug = ArticleSlug::fromTitle('2027 Elections: Nigerian Opposition Parties Agree to Hold Joint Rallies, Strengthen Electoral Cooperation');

        $this->assertSame('2027-elections-nigerian-opposition-parties-agree-hold-joint', $slug);
        $this->assertLessThanOrEqual(60, strlen($slug));
        $this->assertSame('apcs-campaign-strategies-may-be-unintentionally', ArticleSlug::fromTitle("APC's Campaign Strategies May Be Unintentionally Strengthening Peter Obi, Commentator Claims"));
        $this->assertSame('story', ArticleSlug::fromTitle('!!!'));
        $this->assertSame('to-be-or-not', ArticleSlug::fromTitle('To be or not'));
    }

    public function test_new_article_gets_a_short_address_under_news(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/articles', $this->input())->assertSessionHasNoErrors();

        $article = Article::query()->firstOrFail();
        $this->assertSame('2027-elections-nigerian-opposition-parties-agree-hold-joint', $article->slug);
        $this->assertStringEndsWith('/news/2027-elections-nigerian-opposition-parties-agree-hold-joint', $article->url());
    }

    public function test_the_same_headline_twice_gets_a_numbered_address(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/articles', $this->input());
        $this->signIn($owner)->post('/admin/articles', $this->input());

        $this->assertSame(['2027-elections-nigerian-opposition-parties-agree-hold-joint', '2027-elections-nigerian-opposition-parties-agree-hold-joint-2'],
            Article::query()->orderBy('id')->pluck('slug')->all());
    }

    public function test_editor_can_type_an_address_and_taken_addresses_are_refused(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/articles', $this->input(['slug' => 'Opposition Joint Rallies!']))->assertSessionHasNoErrors();
        $this->assertSame('opposition-joint-rallies', Article::query()->firstOrFail()->slug);

        $this->signIn($owner)->post('/admin/articles', $this->input(['slug' => 'opposition-joint-rallies']))->assertSessionHasErrors('slug');
        $this->assertSame(1, Article::query()->count());
    }

    public function test_changing_the_address_of_a_published_story_forwards_the_old_one(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->published($owner, null, ['slug' => 'long-original-address', 'title' => 'Budget passes second reading']);

        $this->signIn($owner)->put("/admin/articles/{$article->id}", [
            'category_id' => $article->category_id, 'title' => $article->title, 'excerpt' => 'Summary', 'body' => 'Body text',
            'body_format' => 'markdown', 'kind' => 'news', 'status' => 'published', 'slug' => 'budget-passes', 'version' => $article->revision,
        ])->assertSessionHasNoErrors();

        $this->assertSame('budget-passes', $article->fresh()->slug);
        $this->get('/news/budget-passes')->assertOk();
        $this->get('/news/long-original-address')->assertStatus(301)->assertRedirect(route('article', 'budget-passes'));
        $this->get('/article/long-original-address')->assertStatus(301)->assertRedirect(route('article', 'budget-passes'));
        $this->assertTrue(AuditLog::query()->where('event', 'article.slug_changed')->exists());

        // Another story can never take over an address that once belonged to this one.
        $this->signIn($owner)->post('/admin/articles', $this->input(['slug' => 'long-original-address']))->assertSessionHasErrors('slug');
    }

    public function test_changing_back_to_an_earlier_address_works(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->published($owner, null, ['slug' => 'first', 'title' => 'Budget passes second reading']);
        $form = fn (string $slug, int $version) => ['category_id' => $article->category_id, 'title' => $article->title, 'excerpt' => 'Summary',
            'body' => 'Body text', 'body_format' => 'markdown', 'kind' => 'news', 'status' => 'published', 'slug' => $slug, 'version' => $version];

        $this->signIn($owner)->put("/admin/articles/{$article->id}", $form('second', $article->revision))->assertSessionHasNoErrors();
        $this->signIn($owner)->put("/admin/articles/{$article->id}", $form('first', $article->fresh()->revision))->assertSessionHasNoErrors();

        $this->assertSame('first', $article->fresh()->slug);
        $this->get('/news/first')->assertOk();
        $this->get('/news/second')->assertRedirect(route('article', 'first'));
    }

    public function test_authors_cannot_change_the_address_of_a_published_story(): void
    {
        $author = $this->staff(Role::Author);
        $article = $this->published($author, null, ['slug' => 'kept-address']);

        $this->signIn($author)->put("/admin/articles/{$article->id}", [
            'category_id' => $article->category_id, 'title' => $article->title, 'excerpt' => 'Summary', 'body' => 'Body text',
            'body_format' => 'markdown', 'kind' => 'news', 'status' => 'published', 'slug' => 'new-address', 'version' => $article->revision,
        ]);

        $this->assertSame('kept-address', $article->fresh()->slug);
    }

    public function test_old_article_addresses_forward_permanently(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->published($owner, null, ['slug' => 'budget-passes']);

        $this->get('/article/budget-passes')->assertStatus(301)->assertRedirect(route('article', 'budget-passes'));
        $this->get('/article/budget-passes?utm_source=whatsapp')->assertStatus(301)->assertRedirect(route('article', 'budget-passes').'?utm_source=whatsapp');
        $this->get('/article/never-existed')->assertNotFound();
        $this->get('/news/never-existed')->assertNotFound();
    }

    public function test_old_addresses_of_unpublished_stories_do_not_forward(): void
    {
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner, null, ['slug' => 'draft-new-address']);
        \Illuminate\Support\Facades\DB::table('article_slug_history')->insert(['article_id' => $draft->id, 'slug' => 'draft-old-address', 'created_at' => now()]);

        $this->get('/article/draft-old-address')->assertNotFound();
        $this->get('/news/draft-old-address')->assertNotFound();
        $this->get('/article/draft-new-address')->assertNotFound();
    }

    public function test_the_migration_shortens_existing_addresses_and_keeps_the_old_ones(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->published($owner, null, ['title' => 'APC campaign strategies may be strengthening Peter Obi, commentator claims',
            'slug' => 'apcs-campaign-strategies-may-be-unintentionally-strengthening-peter-obi-commentator-claims-nxpdxlgn']);
        $old = $article->slug;

        $migration = require database_path('migrations/2026_12_05_000100_reader_analytics_and_short_urls.php');
        (new \ReflectionMethod($migration, 'shortenExistingSlugs'))->invoke($migration);

        $fresh = $article->fresh();
        $this->assertSame('apc-campaign-strategies-may-be-strengthening-peter-obi', $fresh->slug);
        $this->assertTrue(DB::table('article_slug_history')->where('slug', $old)->where('article_id', $article->id)->exists());
        $this->get('/article/'.$old)->assertStatus(301)->assertRedirect(route('article', $fresh->slug));
    }
}
