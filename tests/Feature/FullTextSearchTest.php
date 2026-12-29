<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\User;
use App\Support\TransferMirror;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public function test_a_football_story_found_this_way_has_its_sign_and_its_whole_photo(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('FULLTEXT search applies to MySQL/MariaDB only.');
        }

        Artisan::call('migrate:fresh', ['--force' => true]);
        $user = User::create(['name' => 'FT Author', 'email' => 'ft@example.invalid', 'password' => 'a-long-test-password', 'role' => 'editor']);
        $section = $this->category('transfer-mirror', $this->category('sports'));
        $photo = Media::query()->create(['uuid' => (string) Str::uuid(), 'sha256' => str_repeat('b', 64), 'original_name' => 'player.jpg', 'mime' => 'image/jpeg', 'size' => 1000,
            'width' => 900, 'height' => 1200, 'variants' => [['format' => 'jpeg', 'width' => 480, 'height' => 640, 'path' => 'media/upright/480.jpg']],
            'alt' => 'A player', 'credit' => 'A photographer', 'status' => 'approved', 'scan_status' => 'clean', 'uploaded_by' => $user->id]);
        Article::query()->forceCreate([
            'user_id' => $user->id, 'category_id' => $section->id, 'lead_media_id' => $photo->id, 'title' => 'Northgate Athletic are said to want Dayo Testman',
            'slug' => 'northgate-want-testman', 'excerpt' => 'Reports say the club is interested.', 'body' => 'The striker is said to like the idea.',
            'football_format' => TransferMirror::RADAR, 'status' => 'published', 'kind' => 'news', 'publish_at' => now()->subMinute(), 'first_published_at' => now()->subMinute(), 'indexable' => true,
        ]);

        try {
            $this->get('/search?q=northgate')->assertOk()->assertSee('Northgate Athletic are said to want Dayo Testman')
                ->assertSee('tm-sign-report', false)->assertSee('class="story-row-media tm-pic tm-upright', false);
        } finally {
            Artisan::call('migrate:fresh', ['--force' => true]);
        }
    }
}
