<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Follow-ups of the SEO release (PR 85) found by the release crawl:
 * - URL-1: an address with a trailing slash whose plain form is itself forwarded by the app reaches the final address
 *   in one hop, with its query kept.
 * - URL-2: /topics/<state>?page=N forwards only when page N exists on the state page; otherwise a 404 at once.
 * - /podcast is listed in the pages sitemap only when the page itself may be indexed (it has a public episode).
 */
class SeoAddressFollowUpsTest extends TestCase
{
    use RefreshDatabase;

    private function raw(string $method, string $uri): \Symfony\Component\HttpFoundation\Response
    {
        return $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle(Request::create($uri, $method));
    }

    /** The address a Location header leads to, as a path with its query. */
    private static function pathOf(?string $location): string
    {
        $parts = parse_url((string) $location);

        return ($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    public function test_a_trailing_slash_on_an_address_the_app_forwards_reaches_the_final_address_in_one_hop(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $story = $this->published($editor, $this->category('business'), ['slug' => 'current-slug']);
        DB::table('article_slug_history')->insert(['article_id' => $story->id, 'slug' => 'earlier-slug', 'created_at' => now()]);
        $politics = $this->category('politics');
        $this->category('elections', $politics);
        $imo = Tag::query()->create(['name' => 'Imo State', 'slug' => 'imo-state']);
        $story->tags()->attach($imo);

        $cases = [
            '/news/earlier-slug/?utm_source=x' => '/news/current-slug?utm_source=x',
            '/article/current-slug/?utm_source=x' => '/news/current-slug?utm_source=x',
            '/rss.xml/?utm_source=x' => '/feed.xml?utm_source=x',
            '/sections/elections/?utm_source=x' => '/politics/elections?utm_source=x',
            '/topics/imo-state/?utm_source=x' => '/countries/nigeria/imo?utm_source=x',
        ];
        foreach ($cases as $from => $to) {
            $response = $this->raw('GET', 'http://localhost'.$from);
            $this->assertSame(301, $response->getStatusCode(), $from);
            $this->assertSame($to, self::pathOf($response->headers->get('Location')), $from);
            $this->assertSame(200, $this->raw('GET', 'http://localhost'.$to)->getStatusCode(), $to.' is final');
        }
    }

    public function test_a_trailing_slash_on_a_page_still_forwards_to_the_plain_page_and_counts_no_reading(): void
    {
        config(['site.indexable' => true]);
        $story = $this->published($this->staff(), $this->category('business'), ['slug' => 'a-live-story']);

        $response = $this->raw('GET', 'http://localhost/news/a-live-story/?utm_source=x');
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('/news/a-live-story?utm_source=x', $response->headers->get('Location'));
        $this->assertSame(0, DB::table('article_views')->where('article_id', $story->id)->count(), 'a forward is not a reading');

        $this->assertSame(301, $this->raw('GET', 'http://localhost/sections/business/')->getStatusCode());
        $this->assertSame('/no-such-page', $this->raw('GET', 'http://localhost/no-such-page/')->headers->get('Location'));
    }

    public function test_a_state_topic_forwards_a_page_number_only_when_that_page_exists(): void
    {
        config(['site.indexable' => true, 'site.per_page' => 1]);
        $editor = $this->staff();
        $imo = Tag::query()->create(['name' => 'Imo State', 'slug' => 'imo-state']);
        foreach (['imo-one', 'imo-two'] as $slug) {
            $this->published($editor, $this->category('business'), ['slug' => $slug])->tags()->attach($imo);
        }

        $this->get('/topics/imo-state?page=2')->assertStatus(301)->assertRedirect(route('nigeria.state', 'imo').'?page=2');
        $this->get(route('nigeria.state', 'imo').'?page=2')->assertOk();
        $this->get('/topics/imo-state?page=3')->assertNotFound();
        $this->get('/topics/imo-state?page=999999')->assertNotFound();
        $this->get('/topics/imo-state')->assertStatus(301)->assertRedirect(route('nigeria.state', 'imo'));
    }

    public function test_the_podcast_page_is_in_the_sitemap_only_while_it_may_be_indexed(): void
    {
        config(['site.indexable' => true]);
        $podcast = Category::query()->where('slug', 'podcast')->whereNull('parent_id')->first() ?? $this->category('podcast');
        // A story filed under Podcast without an episode: the section has an indexable story, the podcast page has none.
        $this->published($this->staff(), $podcast, ['slug' => 'no-audio-here']);

        $this->get('/podcast')->assertOk()->assertSee('<meta name="robots" content="noindex', false);
        $pages = (string) $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('<loc>'.route('podcast').'</loc>', $pages);
    }
}
