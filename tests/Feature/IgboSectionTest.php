<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PodcastAudio;
use App\Models\Tag;
use App\Support\IgboSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Igbo News and the grouped header menu (owner's request of 2026-12-12, docs/newsroom/IGBO-DESK.md): the section and
 * its sub-sections, cross-listing through topics, the sub-section filter, the empty state, the sitemap rule, its
 * sub-sections in the header's second row, and every earlier menu address still reachable.
 */
class IgboSectionTest extends TestCase
{
    use RefreshDatabase;

    /** The 16 entries of the flat menu before the change (2026-12-12). */
    private const OLD_MENU = ['politics', 'business', 'technology', 'africa', 'world', 'education', 'science', 'health', 'culture', 'entertainment', 'sports', 'opinion', 'podcast', 'accountability', 'autonomist-movements'];

    private function seedSections(): void
    {
        foreach (self::OLD_MENU as $slug) {
            $this->category($slug);
        }
    }

    private function igbo(string $slug = 'igbo'): Category
    {
        return Category::query()->where('slug', $slug)->firstOrFail();
    }

    public function test_the_migration_matches_the_config_and_is_reversible(): void
    {
        $section = $this->igbo();
        $this->assertNull($section->parent_id);
        $this->assertSame('Igbo News', $section->name);
        $this->assertSame(array_keys(IgboSection::subsections()), $section->children->pluck('slug')->all());
        foreach (IgboSection::subsections() as $slug => $sub) {
            $this->assertSame($sub['name'], $this->igbo($slug)->name);
            $this->assertSame($slug, Str::slug($sub['topic']), 'an editor typing the topic name gets the right topic');
        }
        foreach (IgboSection::topics() as $slug => $name) {
            $this->assertSame($name, Tag::query()->where('slug', $slug)->value('name'));
        }

        $migration = require database_path('migrations/2026_12_12_000300_igbo_section.php');
        $migration->up(); // idempotent
        $this->assertSame(7, Category::query()->whereIn('slug', IgboSection::slugs())->count());

        // A sub-section with a story stays (and so does the section above it); everything unused goes.
        $this->published($this->staff(), $this->igbo('south-east'), ['title' => 'Anambra opens a new market road']);
        $migration->down();
        $this->assertTrue(Category::query()->where('slug', 'south-east')->exists());
        $this->assertTrue(Category::query()->where('slug', 'igbo')->exists());
        $this->assertFalse(Category::query()->where('slug', 'igbo-heritage')->exists());
        $this->assertFalse(Tag::query()->where('slug', 'igbo-heritage')->exists());
        DB::table('articles')->delete();
        $migration->down();
        $this->assertSame(0, Category::query()->whereIn('slug', IgboSection::slugs())->count());
        $migration->up();
        $this->assertSame(7, Category::query()->whereIn('slug', IgboSection::slugs())->count());
    }

    public function test_the_section_lists_its_stories_newest_first_with_cross_listed_stories(): void
    {
        $author = $this->staff();
        $older = $this->published($author, $this->igbo('igbo-heritage'), ['title' => 'Archaeologists report new finds at Igbo-Ukwu', 'publish_at' => now()->subDays(2)]);
        $newer = $this->published($author, $this->igbo(), ['title' => 'Ohanaeze Ndigbo names a new secretary general', 'publish_at' => now()->subHour()]);
        $politics = $this->published($author, $this->category('politics'), ['title' => 'Senate debates South-East security bill', 'publish_at' => now()->subHours(5)]);
        $politics->tags()->attach(Tag::query()->where('slug', 'igbo-politics')->value('id'));
        $unrelated = $this->published($author, $this->category('business'), ['title' => 'Naira steadies at the official window']);

        $page = $this->get('/sections/igbo')->assertOk();
        $page->assertSeeInOrder([$newer->title, $politics->title, $older->title])->assertDontSee($unrelated->title)
            ->assertSee('Filter Igbo News by sub-section')->assertDontSee('No stories yet.');
        // The politics story sits in both sections.
        $this->get('/politics')->assertOk()->assertSee($politics->title);
        // Its topic links to the Igbo page, and the topic address forwards there.
        $this->assertSame(route('section', 'igbo-politics'), Tag::query()->where('slug', 'igbo-politics')->firstOrFail()->url());
        $this->get('/topics/igbo-politics')->assertRedirect(route('section', 'igbo-politics'));
    }

    public function test_the_sub_section_filter_narrows_the_list_and_marks_the_current_page(): void
    {
        $author = $this->staff();
        $heritage = $this->published($author, $this->igbo('igbo-heritage'), ['title' => 'Lejja iron smelting site gets a museum plan']);
        $culture = $this->published($author, $this->igbo('igbo-culture'), ['title' => 'Ofala festival draws crowds to Onitsha']);
        $tagged = $this->published($author, $this->category('culture'), ['title' => 'New Yam festival returns to Enugu']);
        $tagged->tags()->attach(Tag::query()->where('slug', 'igbo-culture')->value('id'));

        $page = $this->get('/sections/igbo-culture')->assertOk();
        $page->assertSee($culture->title)->assertSee($tagged->title)->assertDontSee($heritage->title)
            ->assertSee('<a href="'.route('section', 'igbo-culture').'"  aria-current="page" >Culture &amp; festivals</a>', false)
            ->assertSee('<a href="'.route('section', 'igbo').'" >All Igbo News</a>', false);
        foreach (IgboSection::subsections() as $slug => $sub) {
            $page->assertSee('href="'.route('section', $slug).'"', false);
        }
    }

    public function test_an_empty_section_says_no_stories_yet_and_is_kept_out_of_the_index_and_sitemap(): void
    {
        config(['site.indexable' => true]);
        $this->get('/sections/igbo')->assertOk()->assertSee('No stories yet.')->assertSee('noindex,follow', false);
        $this->get('/sections/igbo-diaspora')->assertOk()->assertSee('No stories yet.');
        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('<loc>'.route('section', 'igbo').'</loc>', $xml);

        // A story from another section carrying an Igbo topic is enough to list the section (once) and that sub-section.
        $story = $this->published($this->staff(), $this->category('politics'), ['title' => 'Governors of the South-East meet in Enugu', 'indexable' => true]);
        $story->tags()->attach(Tag::query()->where('slug', 'south-east')->value('id'));
        app(\App\Services\ContentCache::class)->bump(); // the workflow does this on every public change
        $xml = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertSame(1, substr_count($xml, '<loc>'.route('section', 'igbo').'</loc>'));
        $this->assertSame(1, substr_count($xml, '<loc>'.route('section', 'south-east').'</loc>'));
        $this->assertStringNotContainsString('<loc>'.route('section', 'igbo-diaspora').'</loc>', $xml);
    }

    /*
     * The drop-down menu of #40 was replaced the same day by the two-row header (owner: "Take a look how news platform
     * is been structured please follow the method"). Its two tests are replaced on purpose by the ones below and by
     * tests/Feature/FrontPageLayoutTest.php: the Igbo sub-sections now sit in the header's second row on Igbo pages.
     */
    public function test_igbo_pages_show_the_six_sub_sections_in_the_second_header_row(): void
    {
        $this->seedSections();
        foreach (['/sections/igbo', '/sections/igbo-culture'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            preg_match('~<ul class="nav-row nav-secondary"[^>]*data-nav-sub="igbo">(.*?)</ul>~s', $html, $row);
            $this->assertNotEmpty($row, $path);
            foreach (array_keys(IgboSection::subsections()) as $slug) {
                $this->assertStringContainsString('href="'.route('section', $slug).'"', $row[1], $path.' '.$slug);
            }
            $this->assertMatchesRegularExpression('~<ul class="nav-row nav-primary">(?:(?!</ul>).)*<a href="'.preg_quote(route('section', 'igbo'), '~').'"\s+class="is-active"~s', $html, $path);
        }
        // No inline script: the header needs no JavaScript under the strict CSP.
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)(?![^>]*application\/(ld\+)?json)[^>]*>/', $html);
    }

    public function test_every_old_menu_address_is_reachable_and_new_sections_are_not_lost(): void
    {
        $this->seedSections();
        // Row 1 of the header: exactly these entries, in this order (on every page).
        $front = $this->get('/')->assertOk()->getContent();
        preg_match('~<ul class="nav-row nav-primary">(.*?)</ul>~s', $front, $primary);
        $this->assertNotEmpty($primary);
        preg_match_all('~<a href="[^"]*"[^>]*>([^<]+)</a>~', $primary[1], $labels);
        $this->assertSame(['Home', 'Latest', 'Politics', 'Igbo News', 'Nigeria', 'Africa', 'World', 'Business', 'Technology', 'Health', 'Culture', 'Sport', 'Opinion', 'More'], $labels[1]);

        // The footer's section row alone, on an article page (not the front page or /sections), reaches every old
        // menu address: every section is one click away from every page.
        // The podcast page is one of them once there is an episode (App\Support\PodcastMenu, ReaderPageLinksTest).
        $staff = $this->staff();
        $audio = PodcastAudio::query()->create(['uuid' => (string) Str::uuid(), 'path' => 'podcast/episode.mp3', 'original_name' => 'episode.mp3', 'mime' => 'audio/mpeg',
            'size' => 1000, 'duration_seconds' => 60, 'sha256' => str_repeat('a', 64), 'scan_status' => 'clean', 'uploaded_by' => $staff->id]);
        $this->published($staff, null, ['slug' => 'episode-one', 'kind' => 'podcast', 'audio_id' => $audio->id]);
        $story = $this->published($staff, Category::query()->where('slug', 'business')->firstOrFail(), ['slug' => 'footer-check']);
        $page = $this->get($story->url())->assertOk()->getContent();
        preg_match('~<nav aria-label="Footer sections" class="footer-sections">(.*?)</nav>~s', $page, $footer);
        $this->assertNotEmpty($footer);
        foreach (self::OLD_MENU as $slug) {
            $url = Category::query()->where('slug', $slug)->firstOrFail()->url();
            $this->assertStringContainsString('<a href="'.$url.'"', $footer[1], $slug);
        }
        foreach ([route('home'), route('country', 'nigeria'), route('section', 'igbo'), route('sections')] as $url) {
            $this->assertStringContainsString('<a href="'.$url.'"', $footer[1], $url);
        }
        // The Igbo sub-sections are on the /sections page (and in the Igbo second row, tested above).
        preg_match('~<main id="main"[^>]*>(.*?)</main>~s', $this->get('/sections')->assertOk()->getContent(), $index);
        foreach (IgboSection::slugs() as $slug) {
            $this->assertStringContainsString('<a href="'.route('section', $slug).'"', $index[1], $slug);
        }

        // A section an editor adds later appears under "More" (its second row and the /sections page).
        Category::query()->create(['slug' => 'climate', 'name' => 'Climate', 'description' => 'Climate news.', 'position' => 500]);
        app(\App\Services\ContentCache::class)->bump();
        $sections = $this->get('/sections')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~id="more".*'.preg_quote(route('section', 'climate'), '~').'~s', $sections);
        $this->assertMatchesRegularExpression('~data-nav-sub="more">.*'.preg_quote(route('section', 'climate'), '~').'~s', $sections);
    }
}
