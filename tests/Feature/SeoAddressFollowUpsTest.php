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

    /** The forwarding cases: story, legacy story, fixed redirect, politics sub-section, state topic. */
    private function forwardingAddresses(): array
    {
        $story = $this->published($this->staff(), $this->category('business'), ['slug' => 'current-slug']);
        DB::table('article_slug_history')->insert(['article_id' => $story->id, 'slug' => 'earlier-slug', 'created_at' => now()]);
        $politics = $this->category('politics');
        $this->category('elections', $politics);
        $imo = Tag::query()->create(['name' => 'Imo State', 'slug' => 'imo-state']);
        $story->tags()->attach($imo);

        return ['/news/earlier-slug', '/article/current-slug', '/rss.xml', '/sections/elections', '/topics/imo-state'];
    }

    public function test_a_trailing_slash_on_an_address_the_app_forwards_reaches_the_final_address_in_one_hop(): void
    {
        config(['site.indexable' => true]);
        $cases = [
            '/news/earlier-slug' => '/news/current-slug?utm_source=x',
            '/article/current-slug' => '/news/current-slug?utm_source=x',
            '/rss.xml' => '/feed.xml',
            '/sections/elections' => '/politics/elections',
            '/topics/imo-state' => '/countries/nigeria/imo',
        ];
        $this->assertSame(array_keys($cases), $this->forwardingAddresses());
        foreach ($cases as $from => $to) {
            $response = $this->raw('GET', 'http://localhost'.$from.'/?utm_source=x');
            $this->assertSame(301, $response->getStatusCode(), $from);
            $this->assertSame($to, self::pathOf($response->headers->get('Location')), $from);
            $this->assertSame(200, $this->raw('GET', 'http://localhost'.$to)->getStatusCode(), $to.' is final');
        }
    }

    public function test_a_trailing_slash_address_ends_exactly_where_the_same_address_without_the_slash_ends(): void
    {
        config(['site.indexable' => true]);
        foreach ($this->forwardingAddresses() as $path) {
            foreach (['?utm_source=x&utm_medium=y', '?page=2&utm_source=x', '?q=abc', ''] as $query) {
                $plain = $this->raw('GET', 'http://localhost'.$path.$query);
                $slash = $this->raw('GET', 'http://localhost'.$path.'/'.$query);
                $this->assertSame(301, $slash->getStatusCode(), $path.'/'.$query);
                if ($plain->isRedirection()) {
                    $this->assertSame(self::pathOf($plain->headers->get('Location')), self::pathOf($slash->headers->get('Location')), $path.'/'.$query);
                } else {
                    // Not forwarded (here: a page the state page does not have): the usual 301 to the plain address, which answers the same.
                    $this->assertSame($path.$query, self::pathOf($slash->headers->get('Location')), $path.'/'.$query);
                }
            }
        }
    }

    public function test_the_trailing_slash_pass_starts_no_session(): void
    {
        config(['site.indexable' => true]);
        $addresses = $this->forwardingAddresses();
        $dir = storage_path('framework/testing/slash-sessions-'.bin2hex(random_bytes(4)));
        @mkdir($dir, 0777, true);
        config(['session.driver' => 'file', 'session.files' => $dir]);
        try {
            foreach ($addresses as $path) {
                foreach (['GET', 'HEAD'] as $method) {
                    $response = $this->raw($method, 'http://localhost'.$path.'/?utm_source=x');
                    $this->assertSame(301, $response->getStatusCode(), $method.' '.$path);
                    $this->assertSame([], $response->headers->getCookies(), $method.' '.$path.' sets no cookie');
                }
            }
            $this->assertSame([], array_values(array_diff((array) scandir($dir), ['.', '..'])), 'no session was written');
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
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
        $state = route('nigeria.state', 'imo');

        $this->get('/topics/imo-state?page=2')->assertStatus(301)->assertRedirect($state.'?page=2');
        $this->get($state.'?page=2')->assertOk();
        $this->get('/topics/imo-state')->assertStatus(301)->assertRedirect($state);
        // A page the state page does not have is a 404 at once (and its slash address reaches that 404 in one hop).
        $this->get('/topics/imo-state?page=3')->assertNotFound();
        $slash = $this->raw('GET', 'http://localhost/topics/imo-state/?page=3');
        $this->assertSame(301, $slash->getStatusCode());
        $this->assertSame(404, $this->raw('GET', 'http://localhost'.self::pathOf($slash->headers->get('Location')))->getStatusCode());

        // A page number that is not one (ListingPaginator::pageToForward) is dropped, as on main: on to the state page.
        foreach (['page=abc', 'page=02', 'page[]=2', 'page=999999', 'page=1', 'page='] as $query) {
            $this->get('/topics/imo-state?'.$query)->assertStatus(301)->assertRedirect($state);
            $slash = $this->raw('GET', 'http://localhost/topics/imo-state/?'.$query);
            $this->assertSame(301, $slash->getStatusCode(), $query);
            $this->assertSame(self::pathOf($state), self::pathOf($slash->headers->get('Location')), $query.' with a slash');
        }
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
