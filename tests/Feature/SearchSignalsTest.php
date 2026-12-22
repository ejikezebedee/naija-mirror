<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Media;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\User;
use App\Services\Newsroom\NewsroomAccount;
use App\Services\Newsroom\NewsroomByline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Search signals from the public audit of 2026-12-13 (brief P1 items 5, 6 and 7): one profile for the newsroom desk,
 * one address per listing page, sitemaps / news sitemap / RSS / robots that list only public canonical pages, and
 * NewsArticle structured data that matches the page.
 */
class SearchSignalsTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------- author identity (item 5)

    /** Production as audited: the old unattended runs' editor account and the later system account, both named after the desk. */
    private function twoNewsroomAccounts(): array
    {
        $legacy = $this->staff(Role::Editor, ['name' => 'The Naija Mirror Newsroom', 'job_title' => 'Newsroom']);
        $desk = app(NewsroomAccount::class)->ensure();
        $this->assertSame('the-naija-mirror-newsroom', $legacy->slug);
        $this->assertSame('the-naija-mirror-newsroom-2', $desk->slug);

        return [$legacy, $desk];
    }

    public function test_the_two_newsroom_accounts_become_one_organization_profile_with_a_one_hop_redirect(): void
    {
        config(['site.indexable' => true]);
        [$legacy, $desk] = $this->twoNewsroomAccounts();
        $old = $this->published($legacy, null, ['slug' => 'old-run-story', 'title' => 'Story from the old runs', 'publish_at' => now()->subHours(3)]);
        $new = $this->published($desk, null, ['slug' => 'desk-story', 'title' => 'Story from the desk', 'ai_generated' => true]);
        $reporter = $this->staff(Role::Editor, ['name' => 'Ada Reporter', 'job_title' => 'Political correspondent']);
        $this->published($reporter, null, ['slug' => 'person-story']);

        $merged = NewsroomByline::merge();
        $this->assertSame([['id' => $legacy->id, 'into' => $desk->id]], $merged);
        $this->assertSame([], NewsroomByline::merge(), 'running it again changes nothing');
        $this->assertSame('the-naija-mirror-newsroom', $desk->fresh()->slug, 'the desk takes the plain address');
        $this->assertSame('the-naija-mirror-newsroom-2', $legacy->fresh()->slug);
        $this->assertSame($legacy->id, (int) $old->fresh()->user_id, 'no story is changed');

        $canonical = url('/authors/the-naija-mirror-newsroom');
        // The obsolete address forwards permanently, in one hop, to a page that answers 200; page numbers do not travel.
        $this->get('/authors/the-naija-mirror-newsroom-2')->assertStatus(301)->assertHeader('Location', $canonical);
        $this->get('/authors/the-naija-mirror-newsroom-2?page=2')->assertStatus(301)->assertHeader('Location', $canonical);
        $page = $this->get('/authors/the-naija-mirror-newsroom')->assertOk()
            ->assertSee('Story from the old runs')->assertSee('Story from the desk')->assertDontSee('person-story')
            ->assertSee('Our newsroom')->assertSee('not an individual journalist')->assertDontSee('written with the help of AI')->assertDontSee('written by AI')
            ->assertSee('<link rel="canonical" href="'.$canonical.'">', false);
        $profile = $this->jsonLd($page)[0];
        $this->assertSame('https://schema.org', $profile['@context']);
        $this->assertSame('ProfilePage', $profile['@type']);
        $this->assertSame('Organization', $profile['mainEntity']['@type']);
        $this->assertSame($canonical, $profile['mainEntity']['url']);
        $this->assertSame(url('/').'#publisher', $profile['mainEntity']['parentOrganization']['@id']);

        // Bylines, the article:author tag and structured data of both stories use the one profile, without the old job title.
        foreach ([$old, $new] as $story) {
            $html = $this->get($story->url())->assertOk()->getContent();
            $this->assertStringContainsString('By <a href="'.$canonical.'" rel="author">The Naija Mirror Newsroom</a>', $html);
            $this->assertStringNotContainsString('The Naija Mirror Newsroom</a>, Newsroom', $html);
            $this->assertStringContainsString('<meta property="article:author" content="'.$canonical.'">', $html);
            $author = $this->articleNode($html)['author'][0];
            $this->assertSame(['@type' => 'Organization', 'name' => 'The Naija Mirror Newsroom', 'url' => $canonical, 'parentOrganization' => ['@id' => url('/').'#publisher']], $author);
        }
        // A journalist stays a Person.
        $this->assertSame('Person', $this->articleNode($this->get('/news/person-story')->getContent())['author'][0]['@type']);

        // The pages sitemap lists the desk once, at its one address.
        $pages = $this->get('/sitemaps/pages.xml')->assertOk()->getContent();
        $this->assertSame(1, substr_count($pages, '<loc>'.$canonical.'</loc>'));
        $this->assertStringNotContainsString('the-naija-mirror-newsroom-2', $pages);
        $this->assertStringContainsString('<loc>'.$reporter->publicUrl().'</loc>', $pages);
        $person = $this->jsonLd($this->get($reporter->publicUrl())->assertOk()->assertSee('Our journalists'))[0];
        $this->assertSame(['@context' => 'https://schema.org', '@type' => 'ProfilePage'], array_intersect_key($person, ['@context' => 1, '@type' => 1]));
        $this->assertSame(['@type' => 'Person', 'name' => 'Ada Reporter', 'jobTitle' => 'Political correspondent', 'url' => $reporter->publicUrl(), 'worksFor' => ['@id' => url('/').'#publisher']], $person['mainEntity']);
    }

    public function test_separate_gives_each_account_its_own_profile_and_address_back(): void
    {
        [$legacy, $desk] = $this->twoNewsroomAccounts();
        $this->published($legacy, null, ['slug' => 'old-run-story']);
        NewsroomByline::merge();
        NewsroomByline::separate();

        $this->assertSame('the-naija-mirror-newsroom', $legacy->fresh()->slug);
        $this->assertSame('the-naija-mirror-newsroom-2', $desk->fresh()->slug);
        $this->assertNull($legacy->fresh()->profile_user_id);
        $this->get('/authors/the-naija-mirror-newsroom')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => NewsroomByline::MERGED_EVENT, 'subject' => 'User #'.$legacy->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => NewsroomByline::SEPARATED_EVENT, 'subject' => 'User #'.$legacy->id]);
        // And it can be merged again.
        $this->assertCount(1, NewsroomByline::merge());
        $this->assertSame('the-naija-mirror-newsroom', $desk->fresh()->slug);
    }

    public function test_the_migration_rolls_back_and_forward_cleanly(): void
    {
        [$legacy, $desk] = $this->twoNewsroomAccounts();
        $this->published($legacy, null, ['slug' => 'old-run-story']);
        $migration = require database_path('migrations/2026_12_13_001000_merge_newsroom_byline_profiles.php');

        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('users', 'profile_user_id'));
        $migration->up();
        $this->assertSame($desk->id, (int) \Illuminate\Support\Facades\DB::table('users')->where('id', $legacy->id)->value('profile_user_id'));
        $this->assertSame('the-naija-mirror-newsroom', $desk->fresh()->slug);
        $this->get('/authors/the-naija-mirror-newsroom-2')->assertStatus(301);

        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('users', 'profile_user_id'));
        $this->assertSame('the-naija-mirror-newsroom', $legacy->fresh()->slug, 'addresses as before the release');
        $this->assertSame('the-naija-mirror-newsroom-2', $desk->fresh()->slug);
        $migration->up(); // leave the schema as the other tests expect
    }

    public function test_the_public_api_lists_the_desk_once_at_its_one_address(): void
    {
        [$legacy, $desk] = $this->twoNewsroomAccounts();
        $this->published($legacy, null, ['slug' => 'old-run-story', 'publish_at' => now()->subHour()]);
        $this->published($desk, null, ['slug' => 'desk-story']);
        $reporter = $this->staff(Role::Editor, ['name' => 'Ada Reporter']);
        $this->published($reporter, null, ['slug' => 'person-story', 'publish_at' => now()->subHours(2)]);
        NewsroomByline::merge();
        $canonical = url('/authors/the-naija-mirror-newsroom');

        $authors = $this->getJson('/api/v1/authors')->assertOk()->json('data');
        $this->assertSame([['name' => 'Ada Reporter', 'url' => $reporter->publicUrl()], ['name' => 'The Naija Mirror Newsroom', 'url' => $canonical]],
            array_map(fn ($a) => ['name' => $a['name'], 'url' => $a['url']], $authors));
        $this->assertSame('the-naija-mirror-newsroom', $authors[1]['slug']);
        $this->assertNull($authors[1]['job_title'], 'the profile\'s own job title, not the old account\'s');

        $articles = collect($this->getJson('/api/v1/articles')->assertOk()->json('data'))->keyBy('slug');
        $this->assertSame(['name' => 'The Naija Mirror Newsroom', 'url' => $canonical], $articles['old-run-story']['author']);
        $this->assertSame(['name' => 'The Naija Mirror Newsroom', 'url' => $canonical], $articles['desk-story']['author']);
        $this->assertSame($reporter->publicUrl(), $articles['person-story']['author']['url']);
    }

    public function test_author_pages_work_before_the_migration_has_run(): void
    {
        // The release starts the new image before it migrates: without users.profile_user_id, every account is its own.
        $reporter = $this->staff(Role::Editor, ['name' => 'Ada Reporter']);
        $this->published($reporter);
        $migration = require database_path('migrations/2026_12_13_001000_merge_newsroom_byline_profiles.php');
        $migration->down();
        $this->assertFalse(User::hasProfileColumn());
        $this->get($reporter->publicUrl())->assertOk()->assertSee('<link rel="canonical" href="'.$reporter->publicUrl().'">', false);
        $this->get('/sitemaps/pages.xml')->assertOk();
        $migration->up();
        $this->assertTrue(User::hasProfileColumn());
        // A re-run after a partial failure (column already there) does not fail.
        $migration->up();
    }

    public function test_the_author_canonical_is_the_profile_address_whatever_the_case_of_the_request(): void
    {
        $reporter = $this->staff(Role::Editor, ['name' => 'Ada Reporter']);
        $this->published($reporter);
        $upper = '/authors/'.strtoupper($reporter->slug);
        if (in_array(\Illuminate\Support\Facades\DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            // MariaDB compares the slug case-insensitively: the page answers, but its canonical is the profile's own address.
            $page = $this->get($upper)->assertOk()->assertSee('<link rel="canonical" href="'.$reporter->publicUrl().'">', false);
            $this->assertSame($reporter->publicUrl(), $this->jsonLd($page)[0]['url']);
        } else {
            $this->get($upper)->assertNotFound();
        }
        $this->get($reporter->publicUrl())->assertSee('<link rel="canonical" href="'.$reporter->publicUrl().'">', false);
    }

    public function test_merge_does_nothing_without_a_system_account_or_a_namesake(): void
    {
        $this->staff(Role::Editor, ['name' => 'The Naija Mirror Newsroom']);
        $this->assertSame([], NewsroomByline::merge(), 'no system account');
        User::query()->delete();
        app(NewsroomAccount::class)->ensure();
        $this->assertSame([], NewsroomByline::merge(), 'no other account with the byline');
    }

    public function test_the_about_page_has_a_masthead_built_only_from_real_records(): void
    {
        [$legacy, $desk] = $this->twoNewsroomAccounts();
        NewsroomByline::merge();
        $this->published($desk, null, ['slug' => 'desk-story']);
        $this->published($legacy, null, ['slug' => 'old-story']);
        $reporter = $this->staff(Role::Editor, ['name' => 'Chidi Okafor', 'job_title' => 'Imo correspondent']);
        $this->published($reporter);
        $this->staff(Role::Editor, ['name' => 'Never Published']);

        $html = $this->get('/about')->assertOk()->assertSee('id="masthead"', false)
            ->assertSee('Chidi Okafor')->assertSee('Imo correspondent')->assertDontSee('Never Published')
            ->assertDontSee('Publisher and owner')->assertDontSee('Editor-in-chief')
            ->assertSee(route('corrections'))->assertSee(route('contact'))->getContent();
        // The desk appears once, at its one address, as a desk (not among the journalists).
        $this->assertSame(1, substr_count($html, 'href="'.url('/authors/the-naija-mirror-newsroom').'"'));
        $this->assertStringContainsString('Newsroom desk', $html);

        Setting::put('publisher.legal_name', 'Example Media Ltd');
        Setting::put('contact.editor_in_chief', 'Ngozi Editor');
        Setting::put('contact.corrections_email', 'corrections@example.org');
        $this->get('/about')->assertSee('Publisher and owner')->assertSee('Example Media Ltd')
            ->assertSee('Ngozi Editor')->assertSee('mailto:corrections@example.org', false);
    }

    // ---------------------------------------------------------------- listing pages (item 6)

    private function stories(int $count, array $attributes = [], ?\App\Models\Category $category = null): void
    {
        $editor = $this->staff();
        foreach (range(1, $count) as $i) {
            $this->published($editor, $category, $attributes + ['title' => 'Listed story '.$i, 'slug' => 'listed-'.$i.'-'.Str::lower(Str::random(4)), 'publish_at' => now()->subMinutes($i)]);
        }
    }

    public function test_invalid_page_numbers_are_404_not_redirects_on_every_list(): void
    {
        $politics = $this->category('politics');
        $tag = Tag::create(['name' => 'Budget', 'slug' => 'budget']);
        $this->stories(2, [], $politics);
        Article::query()->each(fn (Article $a) => $a->tags()->attach($tag));
        $author = Article::query()->firstOrFail()->author;

        foreach (['/politics', '/sections/politics-desk', '/topics/budget', '/authors/'.$author->slug, '/podcast', '/autonomist-movements', '/search?q=Listed'] as $path) {
            if ($path === '/sections/politics-desk') {
                $this->category('politics-desk');
            }
            $glue = str_contains($path, '?') ? '&' : '?';
            foreach (['page=abc', 'page=0', 'page=-1', 'page=01', 'page=1.5', 'page[]=2', 'page=100001'] as $bad) {
                $this->get($path.$glue.$bad)->assertNotFound();
            }
            $this->get($path.$glue.'page=1')->assertOk();
            $this->get($path.$glue.'page=')->assertOk(); // an empty page number is page 1, as before
        }
    }

    public function test_page_links_and_canonicals_keep_one_address_per_page(): void
    {
        config(['site.indexable' => true]);
        $this->stories(31, [], $this->category('politics'));

        $second = $this->get('/politics?utm_source=newsletter&fbclid=abc&page=2')->assertOk();
        $second->assertSee('<link rel="canonical" href="'.url('/politics?page=2').'">', false)
            ->assertSee('<link rel="prev" href="'.url('/politics').'">', false)
            ->assertSee('<link rel="next" href="'.url('/politics?page=3').'">', false)
            ->assertSee('href="'.url('/politics').'" rel="prev"', false)
            ->assertDontSee('utm_source')->assertDontSee('fbclid')->assertDontSee('page=1"', false)
            ->assertSee('index,follow', false);
        // Page 1 with tracking parameters is canonical to the plain address.
        $this->get('/politics?utm_source=x')->assertSee('<link rel="canonical" href="'.url('/politics').'">', false)
            ->assertSee('href="'.url('/politics?page=2').'" rel="next"', false);
        $this->get('/politics?page=3')->assertOk()->assertSee('<link rel="canonical" href="'.url('/politics?page=3').'">', false)
            ->assertDontSee('rel="next"', false);
        $this->get('/politics?page=4')->assertNotFound();
        // Titles and descriptions differ from page to page.
        $this->assertNotSame($this->title($this->get('/politics')), $this->title($second));
        $this->assertNotSame($this->description($this->get('/politics')), $this->description($second));

        // Search keeps its query in page links, and only that. (Checked on the paginator search uses: on MySQL/MariaDB,
        // InnoDB FULLTEXT ignores the uncommitted rows of a test, see SeoAndPublicTest; the route is covered on SQLite.)
        $request = \Illuminate\Http\Request::create('/search', 'GET', ['q' => 'Listed', 'utm_source' => 'x', 'page' => '2']);
        $paginator = \App\Support\ListingPaginator::for($request, Article::query()->visible()->orderBy('id'), 15, ['q']);
        $this->assertSame(url('/search?q=Listed'), $paginator->previousPageUrl());
        $this->assertSame(url('/search?q=Listed&page=3'), $paginator->nextPageUrl());
        if (! in_array(\Illuminate\Support\Facades\DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->get('/search?q=Listed&utm_source=x&page=2')->assertOk()->assertSee('href="'.url('/search?q=Listed').'" rel="prev"', false)
                ->assertDontSee('utm_source');
        }
    }

    public function test_an_old_section_address_keeps_the_page_number_when_it_forwards(): void
    {
        $politics = $this->category('politics');
        $nigeria = $this->category('nigeria', $politics);
        $this->stories(16, [], $nigeria);

        $this->get('/sections/nigeria?page=2')->assertStatus(301)->assertHeader('Location', url('/politics/nigeria?page=2'));
        $this->get('/sections/nigeria')->assertStatus(301)->assertHeader('Location', url('/politics/nigeria'));
        // An invalid number is dropped on the way (the forward still lands on a real page; the list itself answers 404).
        $this->get('/sections/nigeria?page=abc')->assertStatus(301)->assertHeader('Location', url('/politics/nigeria'));
        $this->get('/politics/nigeria?page=abc')->assertNotFound();
        $this->get('/politics/nigeria?page=2')->assertOk()->assertSee('<link rel="canonical" href="'.url('/politics/nigeria?page=2').'">', false);
    }

    public function test_igbo_stories_past_the_first_page_are_reachable_and_a_short_list_has_no_page_two(): void
    {
        $igbo = $this->category('igbo');
        $culture = $this->category('culture');
        $this->stories(7, [], $igbo);
        // As audited: one page of stories, no pagination link, and page 2 is 404.
        $this->get('/sections/igbo')->assertOk()->assertDontSee('rel="next"', false);
        $this->get('/sections/igbo?page=2')->assertNotFound();

        // Once there are more than a page (cross-listed stories from other sections count), page 2 is linked and answers 200.
        $tag = Tag::query()->firstOrCreate(['slug' => 'igbo'], ['name' => 'Igbo']);
        $this->stories(9, [], $culture);
        Article::query()->where('category_id', $culture->id)->each(fn (Article $a) => $a->tags()->attach($tag));
        $this->get('/sections/igbo')->assertOk()->assertSee('href="'.url('/sections/igbo?page=2').'" rel="next"', false);
        $this->get('/sections/igbo?page=2')->assertOk()->assertSee('Listed story', false);
        $this->get('/sections/igbo?page=3')->assertNotFound();
    }

    // ---------------------------------------------------------------- sitemaps, news sitemap, RSS, robots (item 6)

    public function test_robots_lists_both_sitemaps_and_blocks_only_private_routes(): void
    {
        config(['site.indexable' => true]);
        $robots = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();
        foreach (['/admin', '/login', '/search', '/preview/', '/invitations/', '/newsletter/', '/ad/'] as $path) {
            $this->assertStringContainsString("Disallow: $path\n", $robots);
        }
        $this->assertStringContainsString('Sitemap: '.route('sitemap'), $robots);
        $this->assertStringContainsString('Sitemap: '.route('sitemap.news'), $robots);
        // Public pages and their assets are never blocked (a noindex page must stay crawlable to be seen).
        foreach (['/news/', '/sections/', '/topics/', '/authors/', '/podcast', '/assets/', '/media/'] as $public) {
            $this->assertStringNotContainsString("Disallow: $public", $robots);
        }

        config(['site.indexable' => false]);
        $this->assertSame("User-agent: *\nDisallow: /\n", $this->get('/robots.txt')->getContent());
    }

    public function test_every_sitemap_entry_is_a_public_canonical_indexable_200_page_and_none_is_missing(): void
    {
        config(['site.indexable' => true]);
        $politics = $this->category('politics');
        $world = $this->category('world');
        $editor = $this->staff(Role::Editor, ['name' => 'Bola Writer']);
        $listed = [];
        foreach (range(1, 4) as $i) {
            $listed[] = $this->published($editor, $i % 2 ? $politics : $world, ['slug' => 'listed-'.$i, 'publish_at' => now()->subDays($i)]);
        }
        $this->published($editor, $politics, ['slug' => 'opinion-piece', 'kind' => 'opinion']);
        $listed[] = Article::query()->where('slug', 'opinion-piece')->firstOrFail();
        // Never listed: draft, future, embargoed, noindex, and the podcast hub without episodes.
        $this->article($editor, $politics, ['slug' => 'a-draft']);
        $this->article($editor, $politics, ['slug' => 'in-the-future', 'status' => 'scheduled', 'publish_at' => now()->addDay()]);
        $this->published($editor, $politics, ['slug' => 'under-embargo', 'embargo_until' => now()->addHour()]);
        $this->published($editor, $politics, ['slug' => 'not-indexable', 'indexable' => false]);
        $this->category('podcast');

        $index = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent());
        $this->assertNotFalse($index);
        $children = array_map(fn ($s) => (string) $s->loc, iterator_to_array($index->sitemap, false));
        $this->assertContains(url('/sitemaps/pages.xml'), $children);
        $this->assertContains(url('/sitemaps/articles-0.xml'), $children);

        $locs = [];
        foreach ($children as $child) {
            $xml = simplexml_load_string($this->get($child)->assertOk()->getContent());
            $this->assertNotFalse($xml, $child);
            foreach ($xml->url as $entry) {
                $locs[] = (string) $entry->loc;
                if (isset($entry->lastmod)) {
                    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', (string) $entry->lastmod);
                }
            }
        }
        $this->assertSame(count($locs), count(array_unique($locs)), 'no address is listed twice');
        foreach ($locs as $loc) {
            $this->assertStringStartsWith(url('/'), $loc);
            $response = $this->get($loc)->assertOk();
            $html = (string) $response->getContent();
            $this->assertStringContainsString('<link rel="canonical" href="'.$loc.'">', $html, $loc.' is its own canonical');
            $this->assertStringNotContainsString('noindex', $this->robotsMeta($html), $loc.' is indexable');
        }

        // The article shards list exactly the public, indexable stories (the regular sitemap keeps older ones too).
        $articleLocs = array_values(array_filter($locs, fn ($l) => str_contains($l, '/news/')));
        sort($articleLocs);
        $expected = array_map(fn (Article $a) => $a->url(), $listed);
        sort($expected);
        $this->assertSame($expected, $articleLocs);
        $this->assertNotContains(url('/podcast'), $locs, 'the podcast hub stays out until it has episodes');
        $this->get('/podcast')->assertOk()->assertSee('<meta name="robots" content="noindex,follow">', false);
    }

    public function test_news_sitemap_is_a_rolling_two_day_window_with_real_dates_and_a_limit(): void
    {
        config(['site.indexable' => true, 'site.news_sitemap_limit' => 3]);
        $editor = $this->staff();
        foreach (range(1, 5) as $i) {
            $this->published($editor, null, ['slug' => 'fresh-'.$i, 'publish_at' => now()->subHours($i), 'first_published_at' => now()->subHours($i)]);
        }
        // Republished today but first published a week ago: it keeps its real date, so it is not "news" again.
        $this->published($editor, null, ['slug' => 'old-but-republished', 'publish_at' => now()->subMinutes(5), 'first_published_at' => now()->subDays(7)]);
        $this->published($editor, null, ['slug' => 'three-days-old', 'publish_at' => now()->subDays(3), 'first_published_at' => now()->subDays(3)]);
        $this->published($editor, null, ['slug' => 'an-opinion', 'kind' => 'opinion']);
        $this->published($editor, null, ['slug' => 'noindex-story', 'indexable' => false]);

        $xml = simplexml_load_string($this->get('/news-sitemap.xml')->assertOk()->getContent());
        $this->assertNotFalse($xml);
        $entries = [];
        foreach ($xml->url as $url) {
            $news = $url->children('http://www.google.com/schemas/sitemap-news/0.9')->news;
            $entries[(string) $url->loc] = (string) $news->publication_date;
            $this->assertSame(config('app.name'), (string) $news->publication->name);
            $this->assertNotSame('', (string) $news->title);
        }
        $this->assertSame([url('/news/fresh-1'), url('/news/fresh-2'), url('/news/fresh-3')], array_keys($entries), 'newest first, at most the limit');
        $fresh = Article::query()->where('slug', 'fresh-1')->firstOrFail();
        $this->assertSame($fresh->first_published_at->toAtomString(), $entries[url('/news/fresh-1')]);

        config(['site.news_sitemap_limit' => 5000]);
        cache()->flush();
        $all = $this->get('/news-sitemap.xml')->getContent();
        $this->assertSame(5, substr_count($all, '<url>'), 'the hard cap is 1,000; only the five fresh stories qualify');
        foreach (['old-but-republished', 'three-days-old', 'an-opinion', 'noindex-story'] as $slug) {
            $this->assertStringNotContainsString('/news/'.$slug.'<', $all);
        }
    }

    public function test_rss_lists_public_stories_at_their_canonical_address(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $this->published($editor, null, ['slug' => 'in-the-feed', 'title' => 'In the feed', 'publish_at' => now()->subMinutes(2)]);
        $this->published($editor, null, ['slug' => 'noindex-feed', 'indexable' => false]);
        $this->article($editor, null, ['slug' => 'draft-feed']);

        $links = fn (string $path) => array_map(fn ($item) => (string) $item->link,
            iterator_to_array(simplexml_load_string($this->get($path)->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8')->getContent())->channel->item, false));
        // The reader feed keeps a story marked "don't show in Google"; the feed for search engines does not.
        $this->assertSame([url('/news/noindex-feed'), url('/news/in-the-feed')], $links('/feed.xml'));
        $this->assertSame([url('/news/in-the-feed')], $links('/feed-index.xml'));
        $this->get('/rss.xml')->assertStatus(301)->assertRedirect(url('/feed.xml'));
    }

    // ---------------------------------------------------------------- structured data and page basics (item 7)

    /** @param list<array{0:int,1:int}> $sizes */
    private function media(User $user, array $sizes): Media
    {
        $uuid = (string) Str::uuid();

        return Media::create([
            'uuid' => $uuid, 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => end($sizes)[0], 'height' => end($sizes)[1], 'sha256' => hash('sha256', $uuid), 'alt' => 'Owerri city centre', 'credit' => 'Staff',
            'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $user->id,
            'variants' => array_map(fn ($s) => ['format' => 'jpeg', 'width' => $s[0], 'height' => $s[1], 'path' => "media/{$uuid}/{$s[0]}.jpg"], $sizes),
        ]);
    }

    /**
     * The one repeatable check of a story's structured data: type, headline = H1, canonical, published and modified
     * times with a time zone, an author with a profile address that answers 200, the publisher, and crawlable images.
     *
     * @return array<string, mixed> the article node
     */
    private function assertArticleSchema(Article $article, string $type): array
    {
        $html = $this->get($article->url())->assertOk()->getContent();
        $graph = $this->jsonLd($html)[0]['@graph'];
        $node = $graph[0];
        $this->assertSame($type, $node['@type']);
        preg_match_all('#<h1[^>]*>(.*?)</h1>#s', $html, $h1);
        $this->assertCount(1, $h1[1], 'one H1');
        $this->assertSame(html_entity_decode(trim(strip_tags($h1[1][0])), ENT_QUOTES | ENT_HTML5), $node['headline']);
        $this->assertSame($article->url(), $node['mainEntityOfPage']);
        $this->assertStringContainsString('<link rel="canonical" href="'.$article->url().'">', $html);
        foreach (['datePublished', 'dateModified'] as $date) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $node[$date], $date.' has a time zone');
        }
        $this->assertSame(($article->first_published_at ?? $article->publish_at)->toAtomString(), $node['datePublished']);
        $this->assertGreaterThanOrEqual(strtotime($node['datePublished']), strtotime($node['dateModified']));
        $author = $node['author'][0];
        $this->assertContains($author['@type'], ['Person', 'Organization']);
        $this->assertNotSame('', $author['name']);
        $this->get($author['url'])->assertOk();
        $this->assertSame(['@id' => url('/').'#publisher'], $node['publisher']);
        $publisher = collect($graph)->firstWhere('@id', url('/').'#publisher');
        $this->assertSame('NewsMediaOrganization', $publisher['@type']);
        $this->assertStringStartsWith('http', $publisher['logo']['url']);
        foreach ($node['image'] ?? [] as $image) {
            $this->assertStringStartsWith(url('/'), $image['url']);
            $this->assertDoesNotMatchRegularExpression('/\.svg($|\?)/', $image['url'], 'a raster image search engines can use');
        }
        $this->assertStringContainsString('max-image-preview:large', $this->robotsMeta($html));
        $this->assertSame('BreadcrumbList', $graph[1]['@type']);
        $this->assertSame($article->url(), end($graph[1]['itemListElement'])['item']);

        return $node;
    }

    public function test_news_and_opinion_structured_data_match_the_page(): void
    {
        config(['site.indexable' => true]);
        $reporter = $this->staff(Role::Editor, ['name' => 'Ada Reporter', 'job_title' => 'Imo correspondent']);
        $long = 'Imo State government says the Owerri–Orlu road will reopen after repairs, and residents ask why the promised completion date of March has passed without any public explanation';
        $news = $this->published($reporter, null, ['slug' => 'owerri-orlu-road', 'title' => $long, 'lead_media_id' => $this->media($reporter, [[800, 450], [1600, 900]])->id,
            'publish_at' => now()->subHours(5), 'first_published_at' => now()->subHours(5), 'content_updated_at' => now()->subHour()]);
        $node = $this->assertArticleSchema($news, 'NewsArticle');
        $this->assertSame($long, $node['headline'], 'the whole headline, not cut at 110 characters');
        $this->assertSame(['@type' => 'Person', 'name' => 'Ada Reporter', 'url' => $reporter->publicUrl(), 'jobTitle' => 'Imo correspondent'], $node['author'][0]);
        $this->assertSame(1600, $node['image'][0]['width']);
        $this->assertSame($news->fresh()->content_updated_at->toAtomString(), $node['dateModified'], 'the last content change');

        $opinion = $this->published($reporter, null, ['slug' => 'a-view', 'title' => 'Why Imo needs a public works register', 'kind' => 'opinion']);
        $this->assertArticleSchema($opinion, 'OpinionNewsArticle');

        // No photo: no image is invented (the headline card is for link previews only, never the story's image).
        $plain = $this->published($reporter, null, ['slug' => 'no-photo', 'illustration' => 'governance']);
        $node = $this->assertArticleSchema($plain, 'NewsArticle');
        $this->assertArrayNotHasKey('image', $node);
        $this->get($plain->url())->assertSee('<meta property="og:image" content="'.\App\Support\ShareCard::url($plain).'">', false);

        // The desk's story: an Organization author whose profile answers 200.
        $desk = app(NewsroomAccount::class)->ensure();
        $node = $this->assertArticleSchema($this->published($desk, null, ['slug' => 'desk-made', 'ai_generated' => true]), 'NewsArticle');
        $this->assertSame('Organization', $node['author'][0]['@type']);
    }

    public function test_public_templates_have_one_h1_and_articles_and_hubs_have_their_own_titles_and_descriptions(): void
    {
        config(['site.indexable' => true]);
        $politics = $this->category('politics');
        $world = $this->category('world');
        $editor = $this->staff(Role::Editor, ['name' => 'Kemi Writer']);
        $tag = Tag::create(['name' => 'Budget', 'slug' => 'budget']);
        $a = $this->published($editor, $politics, ['slug' => 'first', 'title' => 'Senate passes the budget', 'excerpt' => 'The Senate passed the budget on Tuesday.']);
        $b = $this->published($editor, $world, ['slug' => 'second', 'title' => 'Ghana holds talks', 'excerpt' => 'Talks opened in Accra.']);
        $a->tags()->attach($tag);

        $paths = ['/', $a->url(), $b->url(), '/politics', '/sections/world', '/sections', '/topics/budget', $editor->publicUrl(), '/search?q=budget',
            '/about', '/editorial-policy', '/corrections', '/contact', '/podcast', '/autonomist-movements'];
        foreach ($paths as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertSame(1, preg_match_all('#<h1[\s>]#', $html), $path.' has exactly one H1');
        }

        $this->assertNotSame($this->title($this->get($a->url())), $this->title($this->get($b->url())));
        $this->assertNotSame($this->description($this->get($a->url())), $this->description($this->get($b->url())));
        $this->assertNotSame($this->title($this->get('/politics')), $this->title($this->get('/sections/world')));
        $this->assertStringContainsString('Senate passes the budget', $this->title($this->get($a->url())));
    }

    // ---------------------------------------------------------------- helpers

    /** @return list<array<string, mixed>> every JSON-LD block of a page */
    private function jsonLd(TestResponse|string $page): array
    {
        $html = $page instanceof TestResponse ? (string) $page->getContent() : $page;
        preg_match_all('#<script type="application/ld\+json">(.+?)</script>#s', $html, $m);

        return array_map(fn ($json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $m[1]);
    }

    /** @return array<string, mixed> */
    private function articleNode(string $html): array
    {
        return $this->jsonLd($html)[0]['@graph'][0];
    }

    private function robotsMeta(string $html): string
    {
        return preg_match('#<meta name="robots" content="([^"]*)">#', $html, $m) ? $m[1] : '';
    }

    private function title(TestResponse $response): string
    {
        return preg_match('#<title>(.*?)</title>#s', (string) $response->getContent(), $m) ? $m[1] : '';
    }

    private function description(TestResponse $response): string
    {
        return preg_match('#<meta name="description" content="([^"]*)">#', (string) $response->getContent(), $m) ? $m[1] : '';
    }
}
