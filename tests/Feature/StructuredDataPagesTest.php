<?php

namespace Tests\Feature;

use App\Models\ArticleSource;
use App\Models\PodcastAudio;
use App\Models\Setting;
use App\Models\Tag;
use App\Services\Seo\MovementUrlGuard;
use App\Support\Coverage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    /** @return list<string> the JSON-LD blocks of the page, as written */
    private function jsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

        return $m[1];
    }

    public function test_a_story_kept_out_of_google_is_listed_for_readers_but_not_in_the_item_list(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        foreach (['business', Coverage::MOVEMENTS_SECTION] as $slug) {
            $section = $this->category($slug);
            $newest = $this->published($editor, $section, ['slug' => $slug.'-newest', 'title' => 'Newest '.$slug, 'publish_at' => now()->subMinutes(1)]);
            $hidden = $this->published($editor, $section, ['slug' => $slug.'-not-in-google', 'title' => 'Kept out of Google '.$slug, 'publish_at' => now()->subMinutes(2), 'indexable' => false]);
            $oldest = $this->published($editor, $section, ['slug' => $slug.'-oldest', 'title' => 'Oldest '.$slug, 'publish_at' => now()->subMinutes(3)]);

            $address = $slug === 'business' ? $section->url() : route('movements');
            $html = $this->get($address)->assertOk()
                ->assertSee('Kept out of Google '.$slug)->assertSee($hidden->url(), false)
                ->getContent();

            $list = $this->node($html, 'CollectionPage')['mainEntity'];
            $this->assertSame([$newest->url(), $oldest->url()], array_column($list['itemListElement'], 'url'), $address);
            $this->assertSame([1, 2], array_column($list['itemListElement'], 'position'), $address.': positions without a gap');
            $this->assertSame(2, $list['numberOfItems']);
            foreach ($this->jsonLd($html) as $block) {
                $this->assertStringNotContainsString($hidden->slug, $block, $address);
            }
        }
    }

    public function test_the_marked_websites_are_read_once_not_on_every_page_view_and_a_new_mark_counts_at_once(): void
    {
        config(['site.indexable' => true]);
        Setting::put('publisher.same_as', "https://x.com/thenaijamirror\nhttps://news.second-movement.org/about");
        $editor = $this->staff();
        $story = $this->published($editor, $this->category('business'), ['slug' => 'statement-story']);
        ArticleSource::create(['article_id' => $story->id, 'title' => 'Statement', 'url' => 'https://www.marked-movement.net/statement', 'publisher' => 'A movement',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);
        $draft = $this->article($editor, $this->category('business'), ['slug' => 'draft-'.Str::lower(Str::random(6))]);

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'article_sources')) {
                $queries[] = $query->sql;
            }
        });

        $this->get('/')->assertOk();
        $this->assertCount(1, $queries, 'the first view reads the marked websites once');
        $this->assertStringNotContainsString('*', $queries[0], 'only the columns the check needs');
        $this->assertStringContainsString('on_movement_site', $queries[0]);
        foreach (range(1, 5) as $ignored) {
            $publisher = $this->node($this->get('/')->assertOk()->getContent(), 'NewsMediaOrganization');
            $this->assertSame(['https://x.com/thenaijamirror', 'https://news.second-movement.org/about'], $publisher['sameAs']);
        }
        $this->assertCount(1, $queries, 'later views do not read them again');

        // A staff "Yes" on a source of a story that is not public yet (nothing else changes) counts on the next page view.
        ArticleSource::create(['article_id' => $draft->id, 'title' => 'Statement', 'url' => 'https://second-movement.org/statement', 'publisher' => 'Another movement',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);
        $publisher = $this->node($this->get('/')->assertOk()->getContent(), 'NewsMediaOrganization');
        $this->assertSame(['https://x.com/thenaijamirror'], $publisher['sameAs']);
    }

    public function test_a_later_podcast_page_names_its_own_address_and_the_same_series(): void
    {
        config(['site.indexable' => true, 'site.per_page' => 1]);
        $owner = $this->staff();
        $podcast = $this->category('podcast');
        foreach ([1, 2] as $i) {
            $audio = PodcastAudio::create(['uuid' => (string) Str::uuid(), 'path' => 'podcast/ep'.$i.'.mp3', 'original_name' => 'ep'.$i.'.mp3', 'mime' => 'audio/mpeg',
                'size' => 1000, 'duration_seconds' => 3, 'sha256' => str_repeat((string) $i, 64), 'scan_status' => 'clean', 'uploaded_by' => $owner->id]);
            $this->published($owner, $podcast, ['slug' => 'episode-'.$i, 'kind' => 'podcast', 'audio_id' => $audio->id, 'publish_at' => now()->subMinutes($i)]);
        }

        $html = $this->get('/podcast?page=2')->assertOk()->assertSee('<link rel="canonical" href="'.route('podcast').'?page=2">', false)->getContent();
        $page = $this->node($html, 'CollectionPage');
        $this->assertSame(route('podcast').'?page=2', $page['url']);
        $this->assertSame(route('podcast').'?page=2#webpage', $page['@id']);
        $this->assertSame(['@id' => route('podcast').'#series'], $page['mainEntity']);
        $series = $this->node($html, 'PodcastSeries');
        $this->assertSame(route('podcast').'#series', $series['@id']);
        $this->assertSame(route('podcast'), $series['url']);

        $first = $this->node($this->get('/podcast')->assertOk()->getContent(), 'CollectionPage');
        $this->assertSame(route('podcast'), $first['url']);
    }

    public function test_a_coverage_hub_names_the_one_publisher_and_website_by_their_id(): void
    {
        config(['site.indexable' => true]);
        $this->category('politics');

        $html = $this->get('/hubs/nigeria-elections-explained')->assertOk()->getContent();
        $page = $this->node($html, 'CollectionPage');
        $this->assertSame(route('hub', 'nigeria-elections-explained'), $page['url']);
        $this->assertSame(url('/').'#publisher', $page['publisher']['@id']);
        $this->assertArrayNotHasKey('name', $page['publisher'], 'the publisher is named once, by its own entity');
        $this->assertSame(url('/').'#website', $page['isPartOf']['@id']);
        $this->assertSame('Home', $page['breadcrumb']['itemListElement'][0]['name']);
        $this->assertSame(route('hub', 'nigeria-elections-explained'), last($page['breadcrumb']['itemListElement'])['item']);
        $publishers = array_filter($this->nodes($html), fn (array $node) => ($node['@type'] ?? null) === 'NewsMediaOrganization');
        $this->assertCount(1, $publishers);
        $this->assertSame(url('/').'#publisher', array_values($publishers)[0]['@id']);
    }
}
