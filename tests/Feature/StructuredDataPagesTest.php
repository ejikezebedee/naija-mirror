<?php

namespace Tests\Feature;

use App\Models\ArticleSource;
use App\Models\Setting;
use App\Models\Tag;
use App\Services\Seo\MovementUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SEO programme, Phase 3: structured data on every kind of indexable page (listings, publisher pages, the podcast hub),
 * built in one place (SchemaBuilder), describing only what the page shows; and MV-10 for structured data: no movement
 * website in any address put into JSON-LD (MovementUrlGuard).
 */
class StructuredDataPagesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array<string, mixed>> every node of every JSON-LD block on the page */
    private function nodes(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $this->assertNotEmpty($m[1], 'the page has structured data');
        $nodes = [];
        foreach ($m[1] as $block) {
            $data = json_decode($block, true, 512, JSON_THROW_ON_ERROR);
            foreach ($data['@graph'] ?? [$data] as $node) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /** @return array<string, mixed>|null */
    private function node(string $html, string $type): ?array
    {
        foreach ($this->nodes($html) as $node) {
            if (($node['@type'] ?? null) === $type) {
                return $node;
            }
        }

        return null;
    }

    public function test_a_sub_section_page_is_a_collection_with_its_trail_and_its_stories(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $parent = $this->category('region-desk');
        $child = $this->category('sub-desk', $parent);
        $story = $this->published($editor, $child, ['slug' => 'sub-desk-story']);

        $page = $this->node($this->get($child->url())->assertOk()->getContent(), 'CollectionPage');
        $this->assertNotNull($page);
        $this->assertSame($child->url(), $page['url']);
        $this->assertSame('Sub Desk', $page['name']);
        $this->assertSame(['Home', 'Region Desk', 'Sub Desk'], array_column($page['breadcrumb']['itemListElement'], 'name'));
        $this->assertSame([1, 2, 3], array_column($page['breadcrumb']['itemListElement'], 'position'));
        $this->assertSame([$story->url()], array_column($page['mainEntity']['itemListElement'], 'url'));
        $this->assertSame(url('/').'#publisher', $page['publisher']['@id']);
        $this->assertNotNull($this->node($this->get($child->url())->getContent(), 'NewsMediaOrganization'));
    }

    public function test_a_topic_page_and_the_sections_page_are_collections_but_search_is_not(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $tag = Tag::create(['name' => 'Floods', 'slug' => 'floods']);
        foreach (range(1, 3) as $i) {
            $this->published($editor, $this->category('business'), ['slug' => 'flood-'.$i])->tags()->attach($tag);
        }

        $topic = $this->node($this->get($tag->url())->assertOk()->getContent(), 'CollectionPage');
        $this->assertSame(['Home', 'Floods'], array_column($topic['breadcrumb']['itemListElement'], 'name'));
        $this->assertCount(3, $topic['mainEntity']['itemListElement']);
        $this->assertNotNull($this->node($this->get('/sections')->assertOk()->getContent(), 'CollectionPage'));

        $search = $this->get('/search?q=flood')->assertOk()->getContent();
        $this->assertStringNotContainsString('CollectionPage', $search);
    }

    public function test_publisher_pages_say_what_kind_of_page_they_are(): void
    {
        config(['site.indexable' => true]);
        Setting::put('page.about', 'About us.');
        Setting::put('page.editorial_policy', 'Our standards.');

        $about = $this->node($this->get('/about')->assertOk()->getContent(), 'AboutPage');
        $this->assertSame(route('about'), $about['url']);
        $this->assertArrayHasKey('dateModified', $about);
        $this->assertNotNull($this->node($this->get('/editorial-policy')->assertOk()->getContent(), 'WebPage'));
        $this->assertNotNull($this->node($this->get('/contact')->assertOk()->getContent(), 'ContactPage'));
        $this->assertNotNull($this->node($this->get('/corrections')->assertOk()->getContent(), 'WebPage'));
        $this->assertNotNull($this->node($this->get('/privacy')->assertOk()->getContent(), 'WebPage'));
    }

    public function test_the_podcast_hub_describes_the_series_its_episodes_belong_to(): void
    {
        config(['site.indexable' => true]);
        $this->category('podcast');

        $html = $this->get('/podcast')->assertOk()->getContent();
        $series = $this->node($html, 'PodcastSeries');
        $this->assertSame(route('podcast').'#series', $series['@id']);
        $this->assertSame(route('podcast.feed'), $series['webFeed']);
        $this->assertSame(['@id' => route('podcast').'#series'], $this->node($html, 'CollectionPage')['mainEntity']);
    }

    public function test_no_movement_website_reaches_structured_data(): void
    {
        config(['site.indexable' => true]);
        Setting::put('publisher.same_as', "https://www.ipob.org/\nhttps://x.com/thenaijamirror\nhttps://news.marked-movement.net/about\nhttps://www.facebook.com/x?ref=ipob.org\njavascript:alert(1)\nhttps://x.com/thenaijamirror");
        $editor = $this->staff(attributes: ['profile_links' => [['label' => 'Site', 'url' => 'https://ipob.org/staff'], ['label' => 'LinkedIn', 'url' => 'https://www.linkedin.com/in/someone']]]);
        $story = $this->published($editor, $this->category('business'), ['slug' => 'statement-story']);
        ArticleSource::create(['article_id' => $story->id, 'title' => 'Statement', 'url' => 'https://www.marked-movement.net/statement', 'publisher' => 'A movement',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);

        $publisher = $this->node($this->get('/')->assertOk()->getContent(), 'NewsMediaOrganization');
        $this->assertSame(['https://x.com/thenaijamirror'], $publisher['sameAs']);

        $person = $this->node($this->get($editor->publicUrl())->assertOk()->getContent(), 'ProfilePage')['mainEntity'];
        $this->assertSame(['https://www.linkedin.com/in/someone'], $person['sameAs']);

        $guard = new MovementUrlGuard;
        $this->assertFalse($guard->allows('https://radio.marked-movement.net/live'));
        $this->assertFalse($guard->allows('https://punchng.com/live?via=ipob.org'));
        $this->assertFalse($guard->allows('ftp://example.org/'));
        $this->assertTrue($guard->allows('https://www.premiumtimesng.com/news/ipob-story.html'));
    }
}
