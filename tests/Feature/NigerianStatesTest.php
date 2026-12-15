<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Tag;
use App\Services\Seo\SitemapService;
use App\Support\NigerianStates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Nigeria's 36 states and the FCT (SEO programme, phase 8): pages built on the existing topics, noindex and out of
 * the sitemap until they have three public stories; a state topic forwards to its state page.
 */
class NigerianStatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true]);
    }

    private function tag(string $slug, string $name): Tag
    {
        return Tag::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function stories(int $count, Tag $tag, array $attributes = []): void
    {
        $author = $this->staff(Role::Editor);
        for ($i = 0; $i < $count; $i++) {
            $this->published($author, $this->category('states-desk'), $attributes + ['title' => 'State story '.$tag->slug.' '.$i])->tags()->attach($tag);
        }
    }

    private function sitemap(): string
    {
        return (string) $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
    }

    public function test_all_thirty_six_states_and_the_fct_have_a_page_that_is_noindex_while_empty(): void
    {
        $this->assertCount(37, NigerianStates::all());
        foreach (array_keys(NigerianStates::all()) as $slug) {
            $this->get(route('nigeria.state', $slug))->assertOk()->assertSee('noindex,follow', false);
        }
        $this->get(route('nigeria.state', 'fct'))->assertSee('Federal Capital Territory');
        $this->get(route('nigeria.state', 'imo'))->assertSee('Imo State');
        $this->get('/countries/nigeria/atlantis')->assertNotFound();

        $list = $this->get(route('nigeria.states'))->assertOk()->assertSee('noindex,follow', false)->assertSee('no stories yet');
        $list->assertSee('Akwa Ibom State')->assertSee('Zamfara State');
        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('/countries/nigeria/', $xml);
    }

    public function test_a_state_page_becomes_indexable_and_listed_with_three_real_stories(): void
    {
        $imo = $this->tag('imo-state', 'Imo State');
        $this->stories(2, $imo);
        $this->get(route('nigeria.state', 'imo'))->assertSee('noindex,follow', false)->assertSee('State story imo-state 1');

        $this->stories(1, $this->tag('imo', 'Imo'));
        $page = $this->get(route('nigeria.state', 'imo'))->assertOk();
        $page->assertDontSee('noindex', false)->assertSee('index,follow', false);
        $this->get(route('nigeria.states'))->assertDontSee('noindex', false)->assertSee('3 stories');

        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertStringContainsString(route('nigeria.state', 'imo'), $xml);
        $this->assertStringContainsString(route('nigeria.states'), $xml);
        $this->assertStringNotContainsString(route('nigeria.state', 'lagos'), $xml);
        // Listed once, as the state page, never also as a topic page.
        $this->assertStringNotContainsString('/topics/imo', $xml);
    }

    public function test_state_topics_forward_to_the_state_page_and_shared_slugs_stay_put(): void
    {
        $this->get('/topics/'.$this->tag('lagos', 'Lagos')->slug)->assertRedirect(route('nigeria.state', 'lagos'))->assertStatus(301);
        $this->get('/topics/'.$this->tag('niger-state', 'Niger State')->slug)->assertRedirect(route('nigeria.state', 'niger'));
        $this->get('/topics/'.$this->tag('abuja', 'Abuja')->slug)->assertRedirect(route('nigeria.state', 'fct'));

        // "niger" is the country; a topic that only shares a state's slug keeps its own page.
        $this->assertNull(NigerianStates::stateOfTag($this->tag('niger', 'Niger')));
        $this->get('/topics/'.$this->tag('delta', 'Delta Airlines')->slug)->assertOk();
    }

    public function test_the_nigeria_page_links_to_the_states(): void
    {
        $this->get(route('country', 'nigeria'))->assertOk()->assertSee(route('nigeria.states'), false);
        $this->get(route('country', 'ghana'))->assertOk()->assertDontSee(route('nigeria.states'), false);
    }

    public function test_only_stories_that_may_show_in_google_make_a_state_page_indexable(): void
    {
        // Review of PR 71, finding 1: the robots tag and the list of states count what the sitemap counts
        // (Article::scopeIndexable), so a page is never index,follow while it is left out of the sitemap.
        $imo = $this->tag('imo-state', 'Imo State');
        $this->stories(2, $imo);
        $this->stories(1, $imo, ['title' => 'State story kept out of Google', 'indexable' => false]);

        // Three public stories, two of them indexable: readers see all three, Google is told noindex.
        $this->get(route('nigeria.state', 'imo'))->assertOk()->assertSee('noindex,follow', false)
            ->assertSee('State story kept out of Google')->assertSee('State story imo-state 1');
        $this->get(route('nigeria.states'))->assertOk()->assertSee('noindex,follow', false)->assertSee('3 stories');
        $xml = $this->sitemap();
        $this->assertStringNotContainsString(route('nigeria.state', 'imo'), $xml);
        $this->assertStringNotContainsString(route('nigeria.states'), $xml);

        // A state whose stories are all marked "Don't show in Google" stays noindex however many it has.
        $this->stories(4, $this->tag('lagos', 'Lagos'), ['indexable' => false]);
        $this->get(route('nigeria.state', 'lagos'))->assertOk()->assertSee('noindex,follow', false);
        $this->get(route('nigeria.states'))->assertSee('noindex,follow', false)->assertSee('4 stories');
        $this->assertStringNotContainsString(route('nigeria.state', 'lagos'), $this->sitemap());

        // A third indexable story: the page, the list of states and the sitemap all agree.
        $this->stories(1, $this->tag('imo', 'Imo'));
        $this->get(route('nigeria.state', 'imo'))->assertDontSee('noindex', false)->assertSee('index,follow', false);
        $this->get(route('nigeria.states'))->assertDontSee('noindex', false)->assertSee('4 stories');
        $xml = $this->sitemap();
        $this->assertStringContainsString(route('nigeria.state', 'imo'), $xml);
        $this->assertStringContainsString(route('nigeria.states'), $xml);
        $this->assertStringNotContainsString(route('nigeria.state', 'lagos'), $xml);
    }

    public function test_the_list_of_states_and_the_sitemap_count_every_state_in_a_fixed_number_of_queries(): void
    {
        // Review of PR 71, finding 2: one grouped query over the topics' stories, not two queries per state.
        // Each page is fetched once first, so the site-wide parts (menu, settings) are cached and only the page's own
        // queries are counted.
        $count = function (string $url, ?string $pattern = null): int {
            $this->get($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return $pattern === null ? count($log) : count(array_filter($log, fn (array $q) => preg_match($pattern, $q['query']) === 1));
        };
        $this->stories(3, $this->tag('imo-state', 'Imo State'));
        $page = $count(route('nigeria.states'));
        $pivot = $count(route('nigeria.states'), '/article_tag/i');
        // The sitemap shard is cached by the controller, so its builder is run directly.
        $sitemap = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $entries = iterator_to_array(app(SitemapService::class)->shard('pages') ?? [], false);
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return [count(array_filter($log, fn (array $q) => preg_match('/article_tag/i', $q['query']) === 1)), array_column($entries, 'loc')];
        };
        [$sitemapPivot, $locs] = $sitemap();
        $this->assertContains(route('nigeria.state', 'imo'), $locs);

        foreach (['lagos' => 'Lagos', 'kano-state' => 'Kano State', 'abuja' => 'Abuja', 'rivers' => 'Rivers', 'niger-state' => 'Niger State'] as $slug => $name) {
            $this->stories(3, $this->tag($slug, $name));
        }
        $this->get(route('nigeria.states'))->assertSee('Federal Capital Territory')->assertSee('3 stories');
        $this->assertSame($page, $count(route('nigeria.states')), 'the list of states does not run more queries for more states');
        $this->assertLessThanOrEqual(3, $page, 'the state topics, then one grouped count of public and one of indexable stories');
        $this->assertSame(2, $pivot, 'one grouped count of public stories and one of indexable stories');
        [$pivotAfter, $locs] = $sitemap();
        $this->assertSame($sitemapPivot, $pivotAfter, 'the sitemap does not count state by state');
        foreach (['imo', 'lagos', 'kano', 'fct', 'rivers', 'niger'] as $state) {
            $this->assertContains(route('nigeria.state', $state), $locs);
        }
        $this->assertContains(route('nigeria.states'), $locs);
    }

    public function test_the_list_of_states_has_structured_data_for_a_collection_and_its_trail(): void
    {
        // Review of PR 71, finding 3: as on the coverage hubs, so the page is not a page without structured data.
        $html = (string) $this->get(route('nigeria.states'))->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m));
        $schema = json_decode($m[1][0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('https://schema.org', $schema['@context']);
        $nodes = collect($schema['@graph'])->keyBy('@type');
        $this->assertSame(['CollectionPage', 'BreadcrumbList'], $nodes->keys()->all());
        $this->assertSame(route('nigeria.states'), $nodes['CollectionPage']['url']);
        $this->assertSame('Nigeria: news by state', $nodes['CollectionPage']['name']);
        $trail = array_map(fn (array $item) => [$item['position'], $item['name'], $item['item']], $nodes['BreadcrumbList']['itemListElement']);
        $this->assertSame([
            [1, 'Home', route('home')],
            [2, 'Nigeria', route('country', 'nigeria')],
            [3, 'News by state', route('nigeria.states')],
        ], $trail);
    }

    public function test_on_a_state_page_nigeria_goes_to_the_nigeria_page_and_the_states_have_their_own_link(): void
    {
        // Review of PR 71, finding 4: the label "Nigeria" no longer leads to the list of states.
        $page = $this->get(route('nigeria.state', 'imo'))->assertOk();
        $page->assertSee('<a href="'.route('country', 'nigeria').'">Nigeria</a>', false);
        $page->assertDontSee('<a href="'.route('nigeria.states').'">Nigeria</a>', false);
        $page->assertSee('<a href="'.route('nigeria.states').'">News by state: the 36 states and the FCT</a>', false);
    }
}
