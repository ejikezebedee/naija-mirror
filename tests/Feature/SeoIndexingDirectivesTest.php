<?php

namespace Tests\Feature;

use App\Support\Robots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SEO programme, Phase 2 (crawling and indexing) and Phase 6 (Discover): one robots value for every indexable page,
 * asking for large image previews (max-image-preview:large), and a reader feed per section.
 */
class SeoIndexingDirectivesTest extends TestCase
{
    use RefreshDatabase;

    private function robotsOf(string $html): string
    {
        preg_match('/<meta name="robots" content="([^"]*)">/', $html, $m);

        return $m[1] ?? '';
    }

    public function test_every_indexable_page_asks_for_large_image_previews(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $business = $this->category('business');
        $story = $this->published($editor, $business, ['slug' => 'a-business-story']);

        foreach (['/', $story->url(), $business->url(), $editor->publicUrl()] as $url) {
            $this->assertSame(Robots::INDEX, $this->robotsOf($this->get($url)->assertOk()->getContent()), $url);
        }
        $this->assertStringContainsString('max-image-preview:large', Robots::INDEX);
    }

    public function test_pages_that_must_not_be_indexed_keep_their_noindex_value(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $quiet = $this->published($editor, $this->category('business'), ['slug' => 'quiet', 'indexable' => false]);
        $empty = $this->category('agriculture');

        $this->assertSame('noindex,nofollow', $this->robotsOf($this->get($quiet->url())->getContent()));
        $this->assertSame('noindex,follow', $this->robotsOf($this->get($empty->url())->assertOk()->getContent()));
        $this->assertSame('noindex,follow', $this->robotsOf($this->get('/search?q=quiet')->assertOk()->getContent()));
    }

    public function test_nothing_is_indexable_while_the_site_is_not(): void
    {
        config(['site.indexable' => false]);
        $story = $this->published($this->staff(), $this->category('business'), ['slug' => 'staging-story']);

        $this->assertSame('noindex,nofollow', $this->robotsOf($this->get('/')->getContent()));
        $this->assertSame('noindex,nofollow', $this->robotsOf($this->get($story->url())->getContent()));
        $this->assertSame('noindex,follow', $this->robotsOf($this->get('/sections/business')->getContent()));
    }

    public function test_a_section_feed_lists_the_sections_public_stories_and_its_sub_sections(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $world = $this->category('region-desk');
        $asia = $this->category('sub-desk', $world);
        $sport = $this->category('sport');
        $this->published($editor, $world, ['slug' => 'world-story']);
        $this->published($editor, $asia, ['slug' => 'asia-story']);
        $this->published($editor, $world, ['slug' => 'world-noindex', 'indexable' => false]);
        $this->published($editor, $sport, ['slug' => 'sport-story']);
        $this->article($editor, $world, ['slug' => 'world-draft']);

        $response = $this->get('/sections/region-desk/feed.xml')->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8');
        $feed = $response->getContent();
        $xml = simplexml_load_string($feed);
        $this->assertNotFalse($xml, 'the feed is well-formed XML');
        $this->assertSame('Region Desk | '.config('app.name'), (string) $xml->channel->title);
        $this->assertSame($world->url(), (string) $xml->channel->link);
        $this->assertStringContainsString('/news/world-story', $feed);
        $this->assertStringContainsString('/news/asia-story', $feed);
        // A feed is distribution, not a sitemap: a story kept out of Google is still listed for readers.
        $this->assertStringContainsString('/news/world-noindex', $feed);
        $this->assertStringNotContainsString('/news/sport-story', $feed);
        $this->assertStringNotContainsString('world-draft', $feed);
        $this->assertStringContainsString(route('section.feed', 'region-desk'), $feed);

        // The section page advertises its feed.
        $this->get($world->url())->assertSee('href="'.route('section.feed', 'region-desk').'"', false);
    }

    public function test_section_feeds_for_unknown_sections_staging_and_the_podcast(): void
    {
        config(['site.indexable' => true]);
        $this->get('/sections/no-such-section/feed.xml')->assertNotFound();
        $this->category('podcast');
        $this->get('/sections/podcast/feed.xml')->assertRedirect(route('podcast.feed'))->assertStatus(301);

        config(['site.indexable' => false]);
        $this->published($this->staff(), $this->category('business'), ['slug' => 'staging-story']);
        $this->assertStringNotContainsString('staging-story', $this->get('/sections/business/feed.xml')->assertOk()->getContent());
    }

    public function test_robots_txt_does_not_list_section_feeds(): void
    {
        config(['site.indexable' => true]);
        $this->assertStringNotContainsString('feed', $this->get('/robots.txt')->getContent());
    }

    /** The test client trims trailing slashes, so the raw request goes through the HTTP kernel. */
    private function raw(string $method, string $uri): \Symfony\Component\HttpFoundation\Response
    {
        return $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle(\Illuminate\Http\Request::create($uri, $method));
    }

    public function test_an_address_with_a_trailing_slash_forwards_to_the_plain_one(): void
    {
        config(['site.indexable' => true]);
        $story = $this->published($this->staff(), $this->category('business'), ['slug' => 'one-address']);

        $cases = [
            '/news/one-address/' => '/news/one-address',
            '/news/one-address/?utm_source=x&b=2' => '/news/one-address?utm_source=x&b=2',
            '/sections/business//' => '/sections/business',
            // Never an open redirect: leading slashes collapse to one (Symfony refuses backslashes before routing).
            '//evil.example/' => '/evil.example',
            '///evil.example//' => '/evil.example',
        ];
        foreach ($cases as $from => $to) {
            $response = $this->raw('GET', 'http://localhost'.$from);
            $this->assertSame(301, $response->getStatusCode(), $from);
            $this->assertSame($to, $response->headers->get('Location'), $from);
        }
        $this->assertSame(301, $this->raw('HEAD', 'http://localhost/news/one-address/')->getStatusCode());
        $this->assertSame(200, $this->raw('GET', 'http://localhost/')->getStatusCode());
        $this->get($story->url())->assertOk();
        // A form posted to such an address is never turned into a GET.
        $this->assertNotSame(301, $this->raw('POST', 'http://localhost/newsletter/')->getStatusCode());
    }

    public function test_empty_reference_and_data_pages_are_not_indexed_or_listed(): void
    {
        config(['site.indexable' => true]);
        foreach (['/accountability', '/accountability/projects', '/accountability/promises', '/accountability/budgets', '/accountability/evidence', '/data', '/politics/data', '/politics/data/legislation'] as $url) {
            $this->assertSame('noindex,follow', $this->robotsOf($this->get($url)->assertOk()->getContent()), $url);
        }
        $locs = array_column(iterator_to_array(\App\Support\PoliticsSitemap::urls(), false), 'loc');
        $this->assertNotContains(route('politics.data'), $locs);
        $this->assertNotContains(route('politics.data.legislation'), $locs);
    }
}
