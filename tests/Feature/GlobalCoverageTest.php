<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Tag;
use App\Support\Coverage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Global coverage (owner's request of 2026-12-11): region sections with a country filter, country pages, the
 * Autonomist Movements menu item and hub, the sitemap, and the place list shared with the newsroom plugin.
 */
class GlobalCoverageTest extends TestCase
{
    use RefreshDatabase;

    private function movements(): Category
    {
        return Category::query()->where('slug', 'autonomist-movements')->firstOrFail();
    }

    public function test_the_owner_lists_are_complete(): void
    {
        $regions = config('coverage.regions');
        // The 54 countries by African Union region (owner's follow-up, 13 December 2026), then Western Sahara.
        $this->assertSame(['North Africa', 'West Africa', 'Central Africa', 'East Africa', 'Southern Africa', 'Disputed territory'], array_keys($regions['africa']['groups']));
        $african = array_merge(...array_values(array_slice($regions['africa']['groups'], 0, 5)));
        $this->assertCount(54, $african);
        $this->assertCount(54, array_unique($african), 'each African country in one region only');
        $this->assertSame([6, 15, 9, 14, 10], array_map('count', array_values(array_slice($regions['africa']['groups'], 0, 5))));
        $this->assertContains('nigeria', $regions['africa']['groups']['West Africa']);
        $this->assertContains('egypt', $regions['africa']['groups']['North Africa']);
        $this->assertSame(['western-sahara'], $regions['africa']['groups']['Disputed territory']);
        $this->assertCount(53, array_merge(...array_values($regions['asia']['groups'])));
        $this->assertCount(58, array_merge(...array_values($regions['americas']['groups'])));
        // Worldwide coverage (2026-12-14): Europe and Oceania, both carried by the World section.
        $this->assertSame(['Northern Europe', 'Western Europe', 'Southern Europe', 'Eastern Europe'], array_keys($regions['europe']['groups']));
        $this->assertCount(44, array_unique(array_merge(...array_values($regions['europe']['groups']))));
        $this->assertSame(['Australia and New Zealand', 'Melanesia', 'Micronesia', 'Polynesia'], array_keys($regions['oceania']['groups']));
        $this->assertCount(21, array_unique(array_merge(...array_values($regions['oceania']['groups']))));
        $this->assertSame(['world', 'world'], [$regions['europe']['section'], $regions['oceania']['section']]);
        $this->assertNotContains('russia', array_merge(...array_values($regions['europe']['groups'])), 'Russia stays under Asia, as in the owner\'s list');
        $this->assertCount(230, config('coverage.countries'));
        // Every listed place has a name, and every named place is listed.
        $listed = array_values(array_unique(array_merge(...array_map(fn ($r) => array_merge(...array_values($r['groups'])), array_values($regions)))));
        $this->assertEqualsCanonicalizing(array_keys(config('coverage.countries')), $listed);
        $this->assertSame(46, count(Coverage::movementGroups()));
        $this->assertSame(116, Coverage::movementCount());
        foreach (Coverage::movementGroups() as $slug => $group) {
            foreach ($group['movements'] as $movement) {
                $this->assertContains($movement['claim'], ['independence', 'autonomy', 'self-determination', 'irredentism', 'sovereignty dispute', 'unclear'], $slug);
                $this->assertLessThanOrEqual(40, str_word_count($movement['description']), $movement['name']);
                // Neutral wording: no labels that take a side.
                $this->assertDoesNotMatchRegularExpression('/\b(terrorist|freedom fighters?|rebels?|oppress\w*|illegal|legitimate|heroic|bandits?)\b/i', $movement['description'], $movement['name']);
            }
        }
    }

    public function test_the_plugin_outlet_registry_uses_the_same_places(): void
    {
        $registry = json_decode((string) file_get_contents(base_path('newsroom-plugin/skills/source-intelligence/references/outlet-registry.json')), true);
        $places = array_column($registry['places'], 'slug');
        $held = [];
        foreach (array_keys(config('coverage.countries')) as $slug) {
            $this->assertContains($slug, $places, 'outlet registry lacks '.$slug);
        }
        foreach ($registry['places'] as $place) {
            // The slug the plugin offers for a package's `countries` is one the server accepts (or none).
            if ($place['countries_slug'] !== null) {
                $this->assertArrayHasKey($place['countries_slug'], config('coverage.countries'), $place['slug']);
            }
            foreach ($place['outlets'] as $outlet) {
                // An http-only outlet (North Korean state media) is listed for reading only: the gates refuse http sources.
                $this->assertMatchesRegularExpression('#^https://|^http://.+#', $outlet['url'], $outlet['name']);
                if (str_starts_with($outlet['url'], 'http://')) {
                    $this->assertStringContainsString('never cited', $outlet['notes'], $outlet['name']);
                }
                // Outlet review of 2026-12-13 (tools/coverage/README.md): an outlet on hold is listed but never a source
                // (the newsroom runner refuses to submit a story citing it); status "hold" goes with quality "hold" only.
                $this->assertContains($outlet['status'], ['confirmed', 'unconfirmed', 'hold'], $outlet['name']);
                $this->assertSame($outlet['status'] === 'hold', ($outlet['quality'] ?? null) === 'hold', $outlet['name']);
                $this->assertContains($outlet['quality'] ?? 'unreviewed', ['unreviewed', 'approved', 'caution', 'hold'], $outlet['name']);
                if (in_array($outlet['quality'] ?? null, ['caution', 'hold'], true)) {
                    $this->assertNotSame('', $outlet['quality_kind'] ?? '', $outlet['name']);
                    $this->assertNotSame('', $outlet['quality_note'] ?? '', $outlet['name']);
                }
                $held[] = $outlet['status'] === 'hold' ? $outlet['name'] : null;
            }
        }
        $held = array_values(array_filter($held));
        $this->assertCount(14, $held);
        $this->assertSame(count($held), $registry['counts']['hold']);
        $this->assertContains('HumAngle', $held);
        $hosts = array_map(fn (array $o): string => (string) parse_url($o['url'], PHP_URL_HOST), array_merge(...array_column($registry['places'], 'outlets')));
        foreach (['agenda.ge', 'newsday.co.tt', 'abpinfos.com', 'al-masdaronline.net', 'www.searchlight.vc'] as $rejected) {
            $this->assertNotContains($rejected, $hosts, 'rejected by the outlet review: '.$rejected);
        }
    }

    public function test_the_menu_shows_autonomist_movements_and_the_hub_shows_only_news(): void
    {
        // Changed on purpose (owner's decision of 2026-12-12, MV-9: "only news should be here"): the hub no longer shows
        // the reference list of movements, its descriptions, the rules box or the Wikipedia credit.
        $home = $this->get('/')->assertOk();
        $home->assertSee('<a href="'.route('movements').'"', false)->assertSee('Autonomist Movements');
        $this->assertSame(route('movements'), $this->movements()->url());
        // The old section address forwards to the hub.
        $this->get('/sections/autonomist-movements')->assertRedirect(route('movements'));

        $hub = $this->get('/autonomist-movements')->assertOk();
        $hub->assertSee('<h1>Autonomist Movements</h1>', false)->assertSee('No stories yet.')
            ->assertSee('noindex,follow', false)
            // No descriptive content: no rules box, no reference list, no descriptions, no credit.
            ->assertDontSee('How we cover these movements')->assertDontSee('not endorsement')
            ->assertDontSee('Movements by country')->assertDontSee('Kabylia')->assertDontSee('Ambazonia')->assertDontSee('Somaliland')
            ->assertDontSee('Canary Islands')->assertDontSee('Sahrawi Arab Democratic Republic')
            ->assertDontSee('List of active separatist movements in Africa')->assertDontSee('CC BY-SA 4.0')->assertDontSee('wikipedia.org')
            ->assertDontSee('Claim for the independence of the Kabylie region')
            // Without stories there is nothing to filter.
            ->assertDontSee(route('movements.country', 'nigeria'), false);
        $hub->assertDontSee('Indigenous People of Biafra')->assertDontSee('Azimio')->assertDontSee('Polisario');
        // Nor are the server-only watch words and movement websites.
        $hub->assertDontSee('ipobinusa.org')->assertDontSee('Nnamdi Kanu');
    }

    public function test_the_country_filter_is_one_cached_query(): void
    {
        // Review round 1, finding 16: the filter is computed in one query and cached until content changes (bump()).
        $author = $this->staff();
        $nigeria = Tag::query()->create(['name' => 'Nigeria', 'slug' => 'nigeria']);
        $this->published($author, $this->movements(), ['title' => 'Court hears separatist leader appeal in Abuja'])->tags()->attach($nigeria);
        app(\App\Services\ContentCache::class)->bump();
        $tagQueries = function (): int {
            return count(array_filter(DB::getQueryLog(), fn (array $q) => preg_match('/from\s+["`]?tags["`]?/i', $q['query']) === 1));
        };
        DB::enableQueryLog();
        $this->get('/autonomist-movements')->assertOk()->assertSee(route('movements.country', 'nigeria'), false);
        $this->assertLessThanOrEqual(2, $tagQueries(), 'one query for the filter (plus at most one for the story cards)');
        DB::flushQueryLog();
        $this->get('/autonomist-movements/nigeria')->assertOk()->assertSee(route('movements.country', 'nigeria'), false);
        // Cached filter: only the page's own country topic lookup and its paginated story query (count and rows).
        $this->assertLessThanOrEqual(3, $tagQueries(), 'cached: the country page reads only its own country topics');
        DB::disableQueryLog();

        // A new story in another place appears once content changes bump the cache.
        $kenya = Tag::query()->create(['name' => 'Kenya', 'slug' => 'kenya']);
        $this->published($author, $this->movements(), ['title' => 'Coastal council campaigners hold a meeting in Mombasa'])->tags()->attach($kenya);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/autonomist-movements')->assertOk()->assertSee(route('movements.country', 'kenya'), false);
    }

    public function test_hub_and_country_filter_list_only_stories_of_the_section(): void
    {
        $author = $this->staff();
        $nigeria = Tag::query()->create(['name' => 'Nigeria', 'slug' => 'nigeria']);
        $inSection = $this->published($author, $this->movements(), ['title' => 'Court hears separatist leader appeal in Abuja']);
        $inSection->tags()->attach($nigeria);
        $elsewhere = $this->published($author, $this->category('business'), ['title' => 'Naira steadies at the official window']);
        $elsewhere->tags()->attach($nigeria);
        $draft = $this->article($author, $this->movements(), ['title' => 'Unpublished movement draft']);
        $draft->tags()->attach($nigeria);

        // The hub offers a plain country filter over its stories (only places that have stories).
        $this->get('/autonomist-movements')->assertOk()->assertSee($inSection->title)->assertDontSee($elsewhere->title)->assertDontSee($draft->title)
            ->assertSee(route('movements.country', 'nigeria'), false)->assertDontSee(route('movements.country', 'kenya'), false)
            ->assertDontSee('No stories yet.');
        // Changed on purpose (MV-9): the country page is news only, without the list's movement names.
        $this->get('/autonomist-movements/nigeria')->assertOk()->assertSee('Autonomist Movements: Nigeria')->assertDontSee('Biafra')
            ->assertDontSee('reference list')
            ->assertSee($inSection->title)->assertDontSee($elsewhere->title)->assertDontSee($draft->title)
            ->assertSee('noindex,follow', false);
        $this->get('/autonomist-movements/kenya')->assertOk()->assertSee('No stories yet.')->assertSee('noindex,follow', false);
        // France has a country page since worldwide coverage (2026-12-14), but its movements concern overseas territories,
        // so it still has no movement story list (review finding PR78-1).
        $this->get('/autonomist-movements/france')->assertNotFound();
        $this->get('/autonomist-movements/england')->assertNotFound();
        $this->get('/autonomist-movements/atlantis')->assertNotFound();
    }

    public function test_country_pages_list_tagged_stories_from_every_section(): void
    {
        $this->category('africa');
        $author = $this->staff();
        $tag = Tag::query()->create(['name' => 'Ghana', 'slug' => 'ghana']);
        $story = $this->published($author, $this->category('business'), ['title' => 'Cocoa farmers in Ghana report a late harvest']);
        $story->tags()->attach($tag);
        $other = $this->published($author, $this->category('business'), ['title' => 'Kenyan tea exports rise']);

        $page = $this->get('/countries/ghana')->assertOk();
        $page->assertSee('<h1>Ghana</h1>', false)->assertSee($story->title)->assertDontSee($other->title)
            ->assertSee('Ghana’s own local outlets')->assertSee('The Naija Mirror / <a href="'.route('section', 'africa'), false);
        $this->get('/countries/taiwan')->assertOk()->assertSee('A self-governing entity whose international status is disputed.');
        $this->get('/countries/atlantis')->assertNotFound();
        // The topic address forwards to the country page, and topics link there.
        $this->get('/topics/ghana')->assertRedirect(route('country', 'ghana'));
        $this->assertSame(route('country', 'ghana'), $tag->url());
        $plain = Tag::query()->create(['name' => 'Cocoa', 'slug' => 'cocoa']);
        $this->assertSame(route('tag', 'cocoa'), $plain->url());
    }

    public function test_region_pages_offer_a_country_filter_and_world_lists_asia_and_americas(): void
    {
        $this->category('africa');
        $this->get('/sections/africa')->assertOk()->assertSee('Filter by country or territory (55)')
            ->assertSee(route('country', 'nigeria'), false)->assertSee(route('country', 'western-sahara'), false)->assertSee('Disputed territory')
            ->assertSeeInOrder(['<h2>North Africa</h2>', '<h2>West Africa</h2>', '<h2>Central Africa</h2>', '<h2>East Africa</h2>', '<h2>Southern Africa</h2>', '<h2>Disputed territory</h2>'], false);
        $this->get('/sections/asia')->assertOk()->assertSee('Central Asia')->assertSee(route('country', 'hong-kong'), false);
        $this->get('/sections/americas')->assertOk()->assertSee('Territories and dependencies')->assertSee('Falkland Islands (Islas Malvinas)');
        $this->category('business');
        $this->get('/sections/business')->assertOk()->assertDontSee('Filter by country');
    }

    public function test_the_world_section_offers_european_and_pacific_places_and_their_pages_follow_the_thin_page_rule(): void
    {
        config(['site.indexable' => true]);
        $world = $this->category('world');
        $this->get('/sections/world')->assertOk()->assertSee('Filter by country or territory (65)')
            ->assertSeeInOrder(['<h2>Northern Europe</h2>', '<h2>Eastern Europe</h2>', '<h2>Australia and New Zealand</h2>', '<h2>Polynesia</h2>'], false)
            ->assertSee(route('country', 'germany'), false)->assertSee(route('country', 'fiji'), false);
        $this->category('asia');
        $this->get('/sections/asia')->assertOk()->assertDontSee(route('country', 'germany'), false);

        // A new country page: empty, it exists but is kept out of search indexes and out of the sitemap.
        $this->get('/countries/germany')->assertOk()->assertSee('<h1>Germany</h1>', false)
            ->assertSee('The Naija Mirror / <a href="'.$world->url(), false)->assertSee('noindex,follow', false);
        $this->get('/countries/kosovo')->assertOk()->assertSee('recognised by some countries and not by others');
        $germany = Tag::query()->create(['name' => 'Germany', 'slug' => 'germany']);
        foreach (range(1, 2) as $i) {
            $this->published($this->staff(), $world, ['title' => 'Berlin story '.$i])->tags()->attach($germany);
        }
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/countries/germany')->assertOk()->assertSee('noindex,follow', false);
        $this->assertStringNotContainsString(route('country', 'germany'), $this->get('/sitemaps/pages.xml')->assertOk()->getContent());
        // With three stories it is indexable and listed.
        $this->published($this->staff(), $world, ['title' => 'Berlin story 3'])->tags()->attach($germany);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/countries/germany')->assertOk()->assertDontSee('noindex,follow', false);
        $this->assertStringContainsString('<loc>'.route('country', 'germany').'</loc>', $this->get('/sitemaps/pages.xml')->assertOk()->getContent());
        $this->assertStringNotContainsString(route('country', 'fiji'), $this->get('/sitemaps/pages.xml')->getContent());

        // The desk may now tag European and Pacific places; a place the site does not cover is still left out.
        $this->assertSame(['england'], \App\Services\Newsroom\PackageRules::unknownCountries(['countries' => ['germany', 'fiji', 'england']]));
    }

    public function test_the_seeder_puts_asia_and_americas_under_world(): void
    {
        $this->assertNull(Category::query()->where('slug', 'asia')->value('parent_id'));
        $this->seed();
        $world = Category::query()->where('slug', 'world')->value('id');
        $this->assertSame($world, Category::query()->where('slug', 'asia')->value('parent_id'));
        $this->assertSame($world, Category::query()->where('slug', 'americas')->value('parent_id'));
        $this->get('/sections/world')->assertOk()->assertSee(route('section', 'asia'), false)->assertSee(route('section', 'americas'), false);
    }

    public function test_the_migration_is_additive_and_reversible(): void
    {
        $migration = require base_path('database/migrations/2026_12_12_000100_global_coverage.php');
        // A section in use is kept on rollback.
        $this->published($this->staff(), Category::query()->where('slug', 'asia')->firstOrFail(), ['title' => 'Story filed under Asia']);
        $migration->down();
        $this->assertTrue(Category::query()->where('slug', 'asia')->exists());
        $this->assertFalse(Category::query()->where('slug', 'americas')->exists());
        $this->assertFalse(Category::query()->where('slug', 'autonomist-movements')->exists());
        // Running it again does not duplicate anything, and a section edited by staff survives a rollback.
        $migration->up();
        $migration->up();
        $this->assertSame(1, DB::table('categories')->where('slug', 'americas')->count());
        Category::query()->where('slug', 'americas')->update(['description' => 'Edited by an editor.']);
        $migration->down();
        $this->assertTrue(Category::query()->where('slug', 'americas')->exists());
    }

    public function test_the_sitemap_lists_the_hub_and_country_pages_with_enough_reporting(): void
    {
        config(['site.indexable' => true]);
        // Changed on purpose (MV-9): the hub shows only news, so it is listed only once it has a story.
        $this->assertStringNotContainsString(route('movements'), $this->get('/sitemaps/pages.xml')->assertOk()->getContent());
        $author = $this->staff();
        $ghana = Tag::query()->create(['name' => 'Ghana', 'slug' => 'ghana']);
        $nigeria = Tag::query()->create(['name' => 'Nigeria', 'slug' => 'nigeria']);
        foreach (range(1, 3) as $i) {
            $this->published($author, $this->category('business'), ['title' => 'Ghana story '.$i])->tags()->attach($ghana);
            $this->published($author, $this->movements(), ['title' => 'Movement story '.$i])->tags()->attach($nigeria);
        }
        app(\App\Services\ContentCache::class)->bump();
        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<loc>'.route('movements').'</loc>', $xml);
        $this->assertSame(1, substr_count($xml, '<loc>'.route('movements').'</loc>'), 'the hub is listed once');
        $this->assertStringContainsString('<loc>'.route('country', 'ghana').'</loc>', $xml);
        $this->assertStringContainsString('<loc>'.route('movements.country', 'nigeria').'</loc>', $xml);
        $this->assertStringNotContainsString('/topics/ghana', $xml);
        $this->assertStringNotContainsString(route('movements.country', 'kenya'), $xml);
    }

    public function test_countries_whose_movements_are_overseas_territories_never_get_a_movement_list(): void
    {
        // Review finding PR78-1: France, Portugal, Spain and the United Kingdom became country slugs on 2026-12-14. Their
        // movement groups are territories (the Canary Islands, Madeira, Reunion, Chagos), so even with three movement
        // stories tagged with the country, there is no "Autonomist Movements: Spain" list: 404, not linked, not in the sitemap.
        config(['site.indexable' => true]);
        $author = $this->staff();
        foreach (['france' => 'France', 'portugal' => 'Portugal', 'spain' => 'Spain', 'united-kingdom' => 'United Kingdom'] as $slug => $name) {
            $this->assertTrue(Coverage::isCountry($slug), $slug);
            $this->assertFalse(Coverage::hasMovementFilter($slug), $slug);
            $tag = Tag::query()->create(['name' => $name, 'slug' => $slug]);
            foreach (range(1, 3) as $i) {
                $this->published($author, $this->movements(), ['title' => $name.' territory story '.$i])->tags()->attach($tag);
            }
        }
        app(\App\Services\ContentCache::class)->bump();
        $hub = $this->get('/autonomist-movements')->assertOk()->assertSee('Spain territory story 1');
        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        foreach (['france', 'portugal', 'spain', 'united-kingdom'] as $slug) {
            $this->get('/autonomist-movements/'.$slug)->assertNotFound();
            $hub->assertDontSee(route('movements.country', $slug), false);
            $this->assertStringNotContainsString(route('movements.country', $slug), $xml);
            // The country page itself is unaffected: it lists the stories and, with three, is indexable.
            $this->get('/countries/'.$slug)->assertOk()->assertDontSee('noindex,follow', false);
        }
        $this->assertStringContainsString('<loc>'.route('country', 'spain').'</loc>', $xml);
        // Yemen, the other group outside Africa, was a country before 2026-12-14 and keeps its list.
        $this->assertTrue(Coverage::hasMovementFilter('yemen'));
    }

    public function test_the_hub_its_country_lists_and_the_sitemap_include_sub_sections(): void
    {
        config(['site.indexable' => true]);
        $author = $this->staff();
        $biafra = $this->category('biafra-coverage', $this->movements());
        $nigeria = Tag::query()->create(['name' => 'Nigeria', 'slug' => 'nigeria']);
        foreach (range(1, 3) as $i) {
            $this->published($author, $biafra, ['title' => 'Sub-section story '.$i])->tags()->attach($nigeria);
        }
        $this->get('/autonomist-movements')->assertOk()->assertSee('Sub-section story 1');
        $this->get('/autonomist-movements/nigeria')->assertOk()->assertSee('Sub-section story 1')->assertDontSee('noindex,follow', false);
        $this->assertStringContainsString('<loc>'.route('movements.country', 'nigeria').'</loc>', $this->get('/sitemaps/pages.xml')->getContent());
    }

    public function test_the_world_sitemap_entry_counts_its_sub_sections(): void
    {
        config(['site.indexable' => true]);
        $world = $this->category('world');
        $asia = Category::query()->where('slug', 'asia')->firstOrFail();
        $asia->forceFill(['parent_id' => $world->id])->save();
        $this->published($this->staff(), $asia, ['title' => 'Only an Asia story']);

        $this->assertStringContainsString('<loc>'.$world->url().'</loc>', $this->get('/sitemaps/pages.xml')->assertOk()->getContent());
    }

    public function test_the_topic_redirect_keeps_the_page_number(): void
    {
        Tag::query()->create(['name' => 'Ghana', 'slug' => 'ghana']);
        $this->get('/topics/ghana?page=2')->assertStatus(301)->assertRedirect(route('country', 'ghana').'?page=2');
        $this->get('/topics/ghana?page=1')->assertRedirect(route('country', 'ghana'));
        $this->get('/topics/ghana?page=abc')->assertRedirect(route('country', 'ghana'));
    }

    public function test_a_topic_that_only_shares_a_country_slug_keeps_its_own_page(): void
    {
        $jordan = Tag::query()->create(['name' => 'Michael Jordan', 'slug' => 'jordan', 'description' => 'The basketball player.']);
        $this->assertSame(route('tag', 'jordan'), $jordan->url());
        $this->assertNull(Coverage::countryOfTag($jordan));
        $story = $this->published($this->staff(), $this->category('sports'), ['title' => 'A documentary on the basketball great']);
        $story->tags()->attach($jordan);
        $this->get('/topics/jordan')->assertOk()->assertSee('The basketball player.');
        // The country page does not take the unrelated topic's stories.
        $this->get('/countries/jordan')->assertOk()->assertDontSee($story->title);

        // A desk story about Jordan gets its own country topic, beside the unrelated one, and lands on the country page.
        $tagIds = \App\Support\CountryTags::forPackage(['countries' => ['jordan']])['tag_ids'];
        $country = Tag::query()->findOrFail($tagIds[0]);
        $this->assertSame(['jordan-country', 'Jordan'], [$country->slug, $country->name]);
        $this->assertSame(route('country', 'jordan'), $country->url());
        $this->assertSame('Michael Jordan', $jordan->fresh()->name);
        $news = $this->published($this->staff(), $this->category('world'), ['title' => 'Amman hosts regional water talks']);
        $news->tags()->attach($country);
        $this->get('/countries/jordan')->assertOk()->assertSee($news->title)->assertDontSee($story->title);
        $this->get('/topics/jordan-country')->assertRedirect(route('country', 'jordan'));
        // A topic with the country's name (any case or accents) is the country topic and is reused.
        $ghana = Tag::query()->create(['name' => 'GHANA', 'slug' => 'ghana']);
        $this->assertSame([$ghana->id], \App\Support\CountryTags::forPackage(['countries' => ['ghana']])['tag_ids']);
    }
}
