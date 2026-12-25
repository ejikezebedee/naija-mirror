<?php

namespace Tests\Feature;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Search results are a list to read down, best match first or newest first (comparison of 2026-12-25). */
class SearchResultsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_results_are_rows_with_date_section_and_summary(): void
    {
        $this->published($this->staff(), $this->category('politics'), ['title' => 'Senate passes budget', 'slug' => 'budget', 'excerpt' => 'The vote was close.', 'publish_at' => now()->subDays(40)]);
        $html = $this->get('/search?q=budget')->assertOk()->assertSee('The vote was close.')->getContent();
        $this->assertSame(1, substr_count($html, 'class="story-row '));
        $this->assertStringContainsString(now()->subDays(40)->setTimezone('Africa/Lagos')->format('j M Y'), $html);
    }

    public function test_the_reader_chooses_the_order_and_it_stays_on_the_next_page(): void
    {
        config(['site.per_page' => 1]);
        foreach (['older' => 3, 'newer' => 1] as $slug => $days) {
            $this->published($this->staff(), $this->category('politics'), ['title' => "Budget $slug", 'slug' => $slug, 'publish_at' => now()->subDays($days)]);
        }
        config(['search.driver' => 'meilisearch', 'search.meilisearch.host' => 'http://meili.test:7700', 'search.meilisearch.key' => 'test-key']);
        $ids = Article::query()->orderBy('publish_at')->pluck('id');
        Http::fake(['meili.test:7700/*' => Http::response(['hits' => $ids->map(fn (int $id) => ['id' => $id])->all()])]);
        $page = $this->get('/search?q=budget&sort=new')->assertOk()->assertSee('Budget newer')->assertDontSee('Budget older');
        $page->assertSee('aria-current="true">Newest', false)->assertSee('sort=new&amp;page=2', false);
        $this->get('/search?q=budget')->assertOk()->assertSee('aria-current="true">Best match', false)->assertSee('Budget older')->assertDontSee('Budget newer');
        $this->get('/search?q=budget&sort=drop')->assertOk()->assertSee('aria-current="true">Best match', false);
        $this->get('/search?q=budget&sort[]=new')->assertOk();
        $this->get('/search')->assertOk()->assertDontSee('Best match');
    }

    public function test_no_choice_is_offered_while_the_database_searches_which_knows_no_best_match(): void
    {
        foreach (['one', 'two'] as $slug) {
            $this->published($this->staff(), $this->category('politics'), ['title' => "Budget $slug", 'slug' => $slug]);
        }
        $this->get('/search?q=budget')->assertOk()->assertSee('Budget one')->assertDontSee('Best match');
    }
}
