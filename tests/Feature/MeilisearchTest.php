<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Search\SearchIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Search with Meilisearch (Stage 3E).
 *
 * SIMULATION: most tests answer Meilisearch's HTTP API with Http::fake, so they check this application's side
 * (what it sends, how it ranks, filters and falls back), not Meilisearch itself. The last test talks to a real
 * Meilisearch when MEILISEARCH_TEST_HOST and MEILISEARCH_TEST_KEY are set, and is reported as skipped otherwise.
 */
class MeilisearchTest extends TestCase
{
    use RefreshDatabase;

    private function useMeilisearch(): void
    {
        config(['search.driver' => 'meilisearch', 'search.meilisearch.host' => 'http://meili.test:7700', 'search.meilisearch.key' => 'test-key']);
    }

    /**
     * The database fallback is checked for content on SQLite only: MariaDB FULLTEXT cannot see rows inside the test's
     * uncommitted transaction (see FullTextSearchTest, which covers it with committed rows).
     */
    private function assertDatabaseFound(\Illuminate\Testing\TestResponse $response, string $title): void
    {
        $response->assertOk();
        if (\Illuminate\Support\Facades\DB::getDriverName() === 'sqlite') {
            $response->assertSee($title);
        }
    }

    private function story(string $title, array $attributes = []): Article
    {
        return $this->published($this->staff(Role::Editor), null, ['title' => $title, 'slug' => \Illuminate\Support\Str::slug($title)] + $attributes);
    }

    public function test_results_follow_meilisearch_ranking_but_only_visible_stories_are_shown(): void
    {
        $first = $this->story('Lagos flood barriers fail');
        $second = $this->story('Flood relief reaches Lokoja');
        $embargoed = $this->story('Flood report under embargo', ['embargo_until' => now()->addDay()]);
        $draft = $this->story('Flood draft not published', ['status' => 'draft']);
        $this->useMeilisearch();

        Http::fake(['meili.test:7700/indexes/articles/search' => Http::response(['hits' => [
            ['id' => $draft->id], ['id' => $second->id], ['id' => $embargoed->id], ['id' => $first->id],
        ]])]);
        $html = $this->get('/search?q=flood')->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'Lagos flood barriers fail'), strpos($html, 'Flood relief reaches Lokoja'), 'Meilisearch order is kept');
        $this->assertStringNotContainsString('under embargo', $html);
        $this->assertStringNotContainsString('draft not published', $html);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://meili.test:7700/indexes/articles/search'
            && $r['q'] === 'flood' && $r['attributesToRetrieve'] === ['id'] && $r->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function test_search_falls_back_to_the_database_when_meilisearch_is_unavailable(): void
    {
        $this->story('Cassava prices climb in Oyo');
        $this->useMeilisearch();

        Http::fake(['*' => Http::sequence()
            ->pushFailedConnection()
            ->push(['message' => 'internal'], 500)
            ->push(['hits' => []])]);
        // Unreachable: the database answers, and the service is skipped for a minute (no waiting on each search).
        $this->assertDatabaseFound($this->get('/search?q=cassava'), 'Cassava prices climb in Oyo');
        $this->assertDatabaseFound($this->get('/search?q=cassava'), 'Cassava prices climb in Oyo');
        Http::assertSentCount(1);
        // A minute later it is asked again: failing, so the database answers.
        Cache::forget('search:meilisearch-down');
        $this->assertDatabaseFound($this->get('/search?q=cassava'), 'Cassava prices climb in Oyo');
        Http::assertSentCount(2);
        // An empty answer from a working service is an empty result, not a fallback.
        Cache::forget('search:meilisearch-down');
        $this->get('/search?q=cassava')->assertOk()->assertDontSee('Cassava prices climb in Oyo');
    }

    public function test_editorial_changes_update_the_index_and_archiving_removes_it(): void
    {
        $this->useMeilisearch();
        Http::fake(['*' => Http::response(['taskUid' => 7], 202)]);
        $editor = $this->staff(Role::Editor);
        $story = $this->story('Budget hearing', ['body_format' => 'markdown', 'body' => "## Background\n\nThe **committee** met. [Source](https://example.org)"]);
        Http::assertNothingSent();

        // An edit through the editorial workflow (which writes with a compare-and-swap update, not a model save).
        $workflow = app(ArticleWorkflow::class);
        $workflow->update($editor, $story, ['title' => 'Budget hearing adjourned'] + $workflow->currentInput($story), $story->revision);
        Http::assertSent(function (Request $r) use ($story) {
            if ($r->method() !== 'POST' || ! str_contains($r->url(), '/indexes/articles/documents')) {
                return false;
            }
            $doc = $r->data()[0];

            return $doc['id'] === $story->id && $doc['title'] === 'Budget hearing adjourned'
                && str_contains($doc['body'], 'The committee met. Source') && ! str_contains($doc['body'], '**') && ! str_contains($doc['body'], 'https://');
        });

        // Archived: removed from the index.
        $story->refresh();
        $workflow->update($editor, $story, ['status' => 'archived'] + $workflow->currentInput($story), $story->revision);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/indexes/articles/documents/'.$story->id));

        // A scheduled story going live on its own (articles:publish-due) is indexed too.
        $scheduled = $this->story('Census results due', ['status' => 'scheduled', 'publish_at' => now()->subMinute()]);
        $this->artisan('articles:publish-due')->assertSuccessful();
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data()[0]['id'] === $scheduled->id);
    }

    public function test_nothing_is_sent_without_a_search_service(): void
    {
        Http::fake();
        $this->story('Rice harvest improves');
        $this->assertDatabaseFound($this->get('/search?q=rice'), 'Rice harvest improves');
        Http::assertNothingSent();
        $this->artisan('search:rebuild')->expectsOutputToContain('nothing to rebuild')->assertSuccessful();
    }

    public function test_rebuild_fills_a_new_index_swaps_it_in_and_catches_changes_made_meanwhile(): void
    {
        $this->story('Port congestion eases');
        $this->story('Draft only', ['status' => 'draft']);
        $this->travel(10)->minutes();
        // Key set but readers not switched over yet: the index can be filled first (the rollout order).
        config(['search.meilisearch.host' => 'http://meili.test:7700', 'search.meilisearch.key' => 'test-key']);
        $changed = null;

        Http::fake([
            'meili.test:7700/tasks/*' => Http::response(['status' => 'succeeded']),
            'meili.test:7700/indexes/articles' => Http::response(['uid' => 'articles']),
            'meili.test:7700/swap-indexes' => function () use (&$changed) {
                // A story edited while the new index was being filled.
                $changed = $this->story('Edited during the rebuild');

                return Http::response(['taskUid' => 10], 202);
            },
            '*' => Http::response(['taskUid' => 9], 202),
        ]);
        $this->artisan('search:rebuild')->expectsOutputToContain('1 stories')->assertSuccessful();

        $calls = collect(Http::recorded())->map(fn ($pair) => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))->reject(fn ($c) => str_contains($c, '/tasks/'))->values()->all();
        $this->assertSame([
            'DELETE /indexes/articles_rebuild',
            'POST /indexes',
            'PATCH /indexes/articles_rebuild/settings',
            'POST /indexes/articles_rebuild/documents',
            'GET /indexes/articles',
            'POST /swap-indexes',
            'DELETE /indexes/articles_rebuild',
            'POST /indexes/articles/documents',
        ], $calls);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/settings') && $r['displayedAttributes'] === ['id']
            && $r['searchableAttributes'][0] === 'title');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'articles_rebuild/documents') && count($r->data()) === 1);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/indexes/articles/documents?primaryKey=id') && $r->data()[0]['id'] === $changed?->id);
    }

    /** REAL integration: needs a running Meilisearch (MEILISEARCH_TEST_HOST, MEILISEARCH_TEST_KEY). */
    public function test_against_a_real_meilisearch(): void
    {
        $host = getenv('MEILISEARCH_TEST_HOST');
        $key = getenv('MEILISEARCH_TEST_KEY');
        if (! $host || ! $key) {
            $this->markTestSkipped('No real Meilisearch configured (MEILISEARCH_TEST_HOST / MEILISEARCH_TEST_KEY).');
        }
        config(['search.driver' => 'database']);
        $lagos = $this->story('Lagos traffic plan announced', ['body' => 'Okada riders and danfo buses get new lanes.']);
        $kano = $this->story('Kano groundnut harvest', ['body' => 'Farmers report a strong season.']);
        $hidden = $this->story('Embargoed danfo study', ['embargo_until' => now()->addDay()]);
        config(['search.driver' => 'meilisearch', 'search.meilisearch.host' => $host, 'search.meilisearch.key' => $key,
            'search.meilisearch.index' => 'nm_test_'.bin2hex(random_bytes(4)), 'search.meilisearch.timeout' => 10]);

        try {
            $this->assertSame(3, app(SearchIndex::class)->rebuild());
            // Typo tolerance: "danfoo" still finds "danfo".
            $html = $this->get('/search?q=danfoo')->assertOk()->getContent();
            $this->assertStringContainsString('Lagos traffic plan announced', $html);
            $this->assertStringNotContainsString('Embargoed danfo study', $html, 'indexed but not yet visible');
            $this->assertStringNotContainsString('Kano groundnut harvest', $html);
            $this->assertNotNull($hidden->id);
            $this->assertNotNull($kano->id);
            $this->assertNotNull($lagos->id);
        } finally {
            Http::withToken($key)->delete($host.'/indexes/'.config('search.meilisearch.index'));
        }
    }
}
