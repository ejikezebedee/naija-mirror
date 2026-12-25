<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MySQL/MariaDB only: FULLTEXT search over committed rows. RefreshDatabase wraps tests in a
 * transaction that InnoDB full-text indexes cannot see, so this test commits real rows and
 * removes them afterwards. Skipped on SQLite (the LIKE path is covered by SeoAndPublicTest).
 */
class FullTextSearchTest extends TestCase
{
    public function test_fulltext_search_finds_committed_articles(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('FULLTEXT search applies to MySQL/MariaDB only.');
        }

        Artisan::call('migrate:fresh', ['--force' => true]);
        $user = User::create(['name' => 'FT Author', 'email' => 'ft@example.invalid', 'password' => 'a-long-test-password', 'role' => 'editor']);
        $category = Category::create(['name' => 'Business', 'slug' => 'business', 'description' => 'Business']);
        foreach (['groundnut-pyramids' => 'Groundnut pyramids return to Kano', 'groundnut-prices' => 'Groundnut prices fall in Jos'] as $slug => $title) {
            Article::create([
                'user_id' => $user->id, 'category_id' => $category->id, 'title' => $title,
                'slug' => $slug, 'excerpt' => 'Agriculture', 'body' => 'Harvest season report.',
                'status' => 'published', 'kind' => 'news', 'publish_at' => now()->subMinute(), 'indexable' => true,
            ]);
        }

        try {
            $page = $this->get('/search?q=groundnut')->assertOk()->assertSee('Groundnut pyramids return to Kano')->assertDontSee('Best match');
            $this->assertSame(2, substr_count((string) $page->getContent(), 'class="story-row '), 'a list, without a choice this search cannot offer');
            $this->get('/search?q=cassava')->assertOk()->assertDontSee('Groundnut pyramids');
        } finally {
            Artisan::call('migrate:fresh', ['--force' => true]);
        }
    }
}
