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
        Article::create([
            'user_id' => $user->id, 'category_id' => $category->id, 'title' => 'Groundnut pyramids return to Kano',
            'slug' => 'groundnut-pyramids', 'excerpt' => 'Agriculture', 'body' => 'Harvest season report.',
            'status' => 'published', 'kind' => 'news', 'publish_at' => now()->subMinute(), 'indexable' => true,
        ]);

        try {
            $this->get('/search?q=groundnut')->assertOk()->assertSee('Groundnut pyramids return to Kano');
            $this->get('/search?q=cassava')->assertOk()->assertDontSee('Groundnut pyramids');
        } finally {
            Artisan::call('migrate:fresh', ['--force' => true]);
        }
    }
}
