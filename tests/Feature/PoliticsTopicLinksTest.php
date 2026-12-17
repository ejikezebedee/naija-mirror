<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Services\ContentCache;
use App\Support\Hubs;
use App\Support\Navigation;
use App\Support\PoliticsTopics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Empty politics sub-sections are not linked (Search Console, 2026-12-17: 63 pages "Excluded by noindex", most of them
 * politics sub-sections with no story, linked from the header on every page). One rule (App\Support\PoliticsTopics),
 * used by the header, the /sections page, the topic bar on /politics and the hub pages. The pages stay reachable.
 */
class PoliticsTopicLinksTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, Category> */
    private array $topics = [];

    protected function setUp(): void
    {
        parent::setUp();
        $editor = $this->staff();
        $politics = $this->category('politics');
        foreach (['nigeria', 'elections', 'governance', 'fact-check', 'investigations'] as $slug) {
            $this->topics[$slug] = $this->category($slug, $politics);
        }
        // Elections has a published story; Nigeria only a draft and a story scheduled for tomorrow (not visible yet);
        // Governance, Fact check and Investigations have none.
        $this->published($editor, $this->topics['elections'], ['title' => 'INEC fixes date for Anambra rerun', 'slug' => 'inec-rerun']);
        $this->article($editor, $this->topics['nigeria'], ['title' => 'Draft about a party crisis', 'slug' => 'party-draft']);
        $this->article($editor, $this->topics['nigeria'], ['title' => 'Scheduled story', 'slug' => 'scheduled', 'status' => 'scheduled', 'publish_at' => now()->addDay()]);
        // A sub-section of another section is linked as before, with or without stories.
        $this->category('festivals', $this->category('culture'));
        app(ContentCache::class)->bump();
    }

    public function test_the_rule_links_a_politics_sub_section_only_with_a_visible_story(): void
    {
        $load = fn (string $slug) => Category::query()->with('parent')->where('slug', $slug)->firstOrFail();
        $this->assertTrue(PoliticsTopics::linkable($load('elections')));
        $this->assertFalse(PoliticsTopics::linkable($load('nigeria')), 'a draft or a scheduled story does not count');
        $this->assertFalse(PoliticsTopics::linkable($load('governance')));
        $this->assertTrue(PoliticsTopics::linkable($load('festivals')), 'not a politics sub-section');
        $this->assertTrue(PoliticsTopics::linkable($load('politics')), 'the politics section itself');

        // With the flag loaded, the same answers.
        $flagged = PoliticsTopics::withFlag(Category::query()->with('parent'))->get()->keyBy('slug');
        $this->assertTrue(PoliticsTopics::linkable($flagged['elections']));
        $this->assertFalse(PoliticsTopics::linkable($flagged['nigeria']));
        $this->assertSame(['elections'], array_map(fn (Category $c) => $c->slug, PoliticsTopics::linkableOnly(
            $flagged->filter(fn (Category $c) => $c->isPoliticsTopic())->values()
        )));
    }

    public function test_the_header_and_the_sections_page_link_only_sub_sections_with_stories_in_one_query(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = Navigation::build();
        $queries = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'categories'));
        DB::disableQueryLog();
        $this->assertCount(1, $queries, 'the menu is still one query');

        $politics = collect($rows)->firstWhere('key', 'politics');
        $urls = array_column($politics['sub'], 'url');
        $this->assertContains(route('politics.topic', 'elections'), $urls);
        $this->assertContains(route('politics.data'), $urls, 'the political database is not a sub-section');
        foreach (['nigeria', 'governance', 'fact-check', 'investigations'] as $slug) {
            $this->assertNotContains(route('politics.topic', $slug), $urls, $slug);
        }
        $this->assertContains(route('section', 'festivals'), array_column(collect($rows)->firstWhere('key', 'culture')['sub'], 'url'), 'other sub-sections as before, even empty');

        // The /sections page, and the header's second row on a politics page (it shows the politics row there).
        foreach ([route('sections'), route('politics.topic', 'elections'), route('politics.topic', 'governance')] as $page) {
            $html = (string) $this->get($page)->assertOk()->getContent();
            $this->assertStringContainsString('href="'.route('politics.topic', 'elections').'"', $html, $page);
            foreach (['nigeria', 'governance', 'fact-check', 'investigations'] as $slug) {
                if ($page === route('politics.topic', $slug)) {
                    continue; // a page names its own address (canonical link)
                }
                $this->assertStringNotContainsString('href="'.route('politics.topic', $slug).'"', $html, $page.': '.$slug);
            }
        }
    }

    public function test_the_politics_topic_bar_links_only_sub_sections_with_stories_and_the_empty_pages_stay_reachable(): void
    {
        $this->category('business');
        $html = (string) $this->get('/politics')->assertOk()->getContent();
        preg_match('~<nav class="topic-nav" aria-label="Politics topics">(.*?)</nav>~s', $html, $bar);
        $this->assertNotEmpty($bar, 'the topic bar is shown');
        $this->assertStringContainsString(route('politics.topic', 'elections'), $bar[1]);
        $this->assertStringContainsString(route('politics.data'), $bar[1]);
        foreach (['nigeria', 'governance', 'fact-check'] as $slug) {
            $this->assertStringNotContainsString(route('politics.topic', $slug), $bar[1], $slug);
        }

        // The empty sub-section still answers, kept out of search indexes while empty (no 404).
        $empty = $this->get('/politics/governance')->assertOk();
        $this->assertMatchesRegularExpression('~<meta name="robots" content="[^"]*noindex~', (string) $empty->getContent());
        $this->get('/politics/elections')->assertOk();
    }

    public function test_the_politics_topic_bar_keeps_the_political_database_when_no_sub_section_has_a_story(): void
    {
        \App\Models\Article::query()->update(['status' => 'draft']);
        app(ContentCache::class)->bump();
        $html = (string) $this->get('/politics')->assertOk()->getContent();
        preg_match('~<nav class="topic-nav" aria-label="Politics topics">(.*?)</nav>~s', $html, $bar);
        $this->assertNotEmpty($bar);
        $this->assertStringContainsString(route('politics.data'), $bar[1]);
        $this->assertStringNotContainsString('/politics/elections', $bar[1]);
    }

    public function test_hub_links_skip_empty_politics_sub_sections(): void
    {
        $this->category('business');
        $this->assertNotNull(Hubs::link(['label' => 'Elections', 'route' => 'politics.topic', 'params' => ['elections']]));
        $this->assertNull(Hubs::link(['label' => 'Fact check', 'route' => 'politics.topic', 'params' => ['fact-check']]));
        $this->assertNull(Hubs::link(['label' => 'Nigerian politics', 'route' => 'politics.topic', 'params' => ['nigeria']]));
        $this->assertNull(Hubs::link(['label' => 'Governance', 'section' => 'governance']));
        $this->assertSame(route('politics.topic', 'elections'), Hubs::link(['label' => 'Elections', 'section' => 'elections'])['url'] ?? null);
        $this->assertNotNull(Hubs::link(['label' => 'Business', 'section' => 'business']), 'other sections as before');
        $this->assertNotNull(Hubs::link(['label' => 'Political database', 'route' => 'politics.data']));
        $this->assertNull(Hubs::link(['label' => 'Missing', 'route' => 'politics.topic', 'params' => ['no-such-topic']]));
    }
}
