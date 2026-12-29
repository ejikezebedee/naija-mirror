<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Category;
use App\Models\Setting;
use App\Support\Navigation;
use App\Support\TransferMirror;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Transfer Mirror at /football: its front page, a page for each format, the signs of a transfer, and its switch. All names are made up. */
class FootballPagesTest extends TestCase
{
    use RefreshDatabase;

    private Category $sport;

    private Category $section;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true]);
        $this->sport = $this->category('sports');
        (require database_path('migrations/2026_12_31_0201_football_section.php'))->up();
        $this->section = Category::query()->where('slug', TransferMirror::SECTION)->sole();
    }

    /** @param  array<string, string|int>  $deal */
    private function story(string $title, ?string $format = null, ?string $status = null, array $deal = [], int $minutes = 60): Article
    {
        return $this->published($this->staff(), $this->section, ['title' => $title, 'kind' => 'news', 'football_format' => $format, 'transfer_status' => $status,
            'transfer_deal' => TransferMirror::encode($deal), 'publish_at' => now()->subMinutes($minutes), 'first_published_at' => now()->subMinutes($minutes)]);
    }

    private function menu(): string
    {
        return (string) json_encode(Navigation::build(), JSON_UNESCAPED_SLASHES);
    }

    private function sitemap(): string
    {
        return (string) $this->get('/sitemaps/pages.xml')->getContent();
    }

    public function test_feeds_the_api_and_the_newsletter_put_the_sign_in_words_before_an_unfinished_transfer(): void
    {
        $stories = collect([
            'Negotiations: ' => $this->story('Example City in talks for Dayo Testman', 'transfer-radar', 'negotiations', [], 10),
            'Report: ' => $this->story('Example City want to sign Ada Testwoman', 'breaking-news', null, [], 20),
            '' => $this->story('Tobi Testman joins Example City', 'deal-sealed', 'deal-sealed', ['player' => 'Tobi Testman', 'to' => 'Example City'], 30),
            ' ' => $this->published($this->staff(), $this->category('business'), ['title' => 'A bank wants to sign a paper']),
        ]);
        $campaign = new \App\Models\NewsletterCampaign(['subject' => 'Briefing', 'article_ids' => $stories->pluck('id')->all()]);
        $mail = ['campaign' => $campaign, 'stories' => $campaign->stories(), 'unsubscribeUrl' => null, 'address' => null];
        $places = [
            'feed' => [(string) $this->get('/feed.xml')->assertOk()->getContent(), '<title>%s</title>'],
            'feed for search' => [(string) $this->get('/feed-index.xml')->assertOk()->getContent(), '<title>%s</title>'],
            'section feed' => [(string) $this->get('/sections/transfer-mirror/feed.xml')->assertOk()->getContent(), '<title>%s</title>'],
            'api' => [(string) $this->getJson('/api/v1/articles')->assertOk()->getContent(), '"title":"%s"'],
            'mail' => [view('mail.newsletter-issue', $mail)->render(), '>%s</a>'],
            'mail in plain text' => [view('mail.newsletter-issue-text', $mail)->render(), "\n%s\n"],
        ];
        foreach ($places as $place => [$text, $form]) {
            foreach ($stories as $sign => $story) {
                if ($place !== 'section feed' || $sign !== ' ') {
                    $this->assertStringContainsString(sprintf($form, trim($sign.$story->title)), str_replace("\r", '', $text), $place);
                }
            }
        }
        // The title a shared link carries, on the story's page and behind the short link, the words of the share buttons, and Google News.
        $news = (string) $this->get('/news-sitemap.xml')->assertOk()->getContent();
        foreach ($stories as $sign => $story) {
            $told = trim($sign.$story->title);
            $this->assertStringContainsString('<news:title>'.$told.'</news:title>', $news);
            foreach ([$story->url(), \App\Support\ShortLink::url($story)] as $n => $address) {
                $page = (string) $this->withHeaders($n === 1 ? ['User-Agent' => 'WhatsApp/2.23'] : [])->get($address)->assertOk()->getContent();
                foreach (['<meta property="og:title" content="', '<meta name="twitter:title" content="', '<title>'] as $tag) {
                    $this->assertStringContainsString($tag.$told.' | ', $page, $address);
                }
            }
            $this->assertStringContainsString('data-share-title="'.$told.'"', (string) $this->get($story->url())->getContent());
            $this->assertStringContainsString('*'.$told.'*', \App\Support\ShortLink::message($story));
        }
        // A title that staff wrote for search engines gets the word too.
        $stories['Negotiations: ']->forceFill(['seo_title' => 'Example City and Testman'])->save();
        app(\App\Services\ContentCache::class)->bump();
        $this->get($stories['Negotiations: ']->url())->assertOk()->assertSee('<meta property="og:title" content="Negotiations: Example City and Testman | ', false);
        $this->getJson('/api/v1/articles/'.$stories['Report: ']->slug)->assertOk()->assertJsonFragment(['title' => 'Report: Example City want to sign Ada Testwoman']);
    }

    /** The sign asks for the section of a story that speaks of a transfer or a contract, so a list loads the sections at once. */
    public function test_lists_with_signs_ask_for_all_sections_at_once(): void
    {
        $business = $this->category('business');
        $author = $this->staff();
        $make = function (int $from, int $to) use ($business, $author): void {
            foreach (range($from, $to) as $n) {
                $story = $this->published($author, $business, ['title' => 'Firm '.$n.' signed a contract', 'slug' => 'firm-'.$n, 'publish_at' => now()->subMinutes($n)]);
                \Illuminate\Support\Facades\DB::table('article_views')->insert(['article_id' => $story->id, 'day' => now()->toDateString(), 'views' => 100 - $n]);
            }
        };
        $ask = function (string $address): int {
            app(\App\Services\ContentCache::class)->bump();
            \Illuminate\Support\Facades\DB::flushQueryLog();
            \Illuminate\Support\Facades\DB::enableQueryLog();
            $this->get($address)->assertOk();
            \Illuminate\Support\Facades\DB::disableQueryLog();

            return collect(\Illuminate\Support\Facades\DB::getQueryLog())->filter(fn (array $q) => preg_match('/from ["`]categories["`]/', $q['query']) === 1)->count();
        };
        $make(1, 4);
        $pages = ['/news-sitemap.xml', '/feed.xml', '/feed-index.xml', '/api/v1/articles', '/news/firm-1'];
        $few = array_map($ask, $pages);
        $make(5, 12);
        $this->assertSame(array_combine($pages, $few), array_combine($pages, array_map($ask, $pages)));
        $this->assertLessThanOrEqual(1, $few[0], 'the news sitemap');
        $this->assertStringContainsString('Firm 12 signed a contract', (string) $this->get('/news-sitemap.xml')->getContent());
    }

    public function test_an_empty_section_tells_the_truth_and_nothing_leads_to_it(): void
    {
        $this->get('/football')->assertOk()->assertSee('No football story has been published here yet')->assertSee('noindex')->assertDontSee('Transfer Radar');
        $this->get('/football/wonderkids')->assertOk()->assertSee('No story here yet')->assertSee('noindex');
        $this->get('/sections/sports')->assertOk()->assertDontSee('/football');
        $this->get('/sections')->assertOk()->assertDontSee('/football');
        $this->assertStringNotContainsString('/football', $this->menu().$this->sitemap());
        $this->get('/football/gossip')->assertNotFound();
    }

    public function test_the_front_page_shows_the_newest_story_large_and_only_formats_with_stories(): void
    {
        $older = $this->story('Northgate Athletic are said to want Dayo Testman', TransferMirror::RADAR, 'interest', ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic'], 90);
        $newest = $this->story('Harbour Rovers win the derby in the rain', 'matchday', minutes: 5);
        $plain = $this->story('How a small academy fills its pitches', minutes: 200);

        $page = $this->get('/football')->assertOk()->assertSee('<link rel="canonical" href="'.route('football').'">', false)->assertDontSee('noindex')
            ->assertSee('TRANSFER MIRROR')->assertSee('Powered by The Naija Mirror')->assertSeeInOrder([$newest->title, 'Transfer Radar', $older->title, $plain->title]);
        $page->assertSee(route('football.format', 'matchday'))->assertDontSee(route('football.format', 'wonderkids'))->assertDontSee('Football History');
        $this->assertSame(1, substr_count((string) preg_replace('/<head>.*<\/head>/s', '', (string) $page->getContent()), '>'.$newest->title.'<'), 'the newest story stands once');
        // The rules of the site: no script or style written into the page.
        $this->assertDoesNotMatchRegularExpression('/<main.*\sstyle="/s', (string) $page->getContent());
    }

    public function test_every_way_in_leads_to_one_address(): void
    {
        $story = $this->story('Harbour Rovers win the derby in the rain', 'matchday');
        $this->get('/sections/transfer-mirror')->assertRedirect(route('football'))->assertStatus(301);
        $this->get('/sections/sports')->assertOk()->assertSee(route('football'))->assertSee($story->title);
        $this->get('/sections')->assertOk()->assertSee(route('football'));
        $this->assertStringContainsString(route('football'), $this->menu());
        $this->get('/sections/transfer-mirror/feed.xml')->assertOk()->assertSee($story->title)->assertSee(route('football'));
        $this->get('/football')->assertSee(route('section.feed', 'transfer-mirror'));
        $map = $this->sitemap();
        $this->assertStringContainsString('<loc>'.route('football').'</loc>', $map);
        $this->assertStringContainsString('<loc>'.route('football.format', 'matchday').'</loc>', $map);
        $this->assertStringNotContainsString('wonderkids', $map);
        $this->get($story->url())->assertOk()->assertSee(route('football'))->assertSee(route('football.format', 'matchday'));
    }

    public function test_a_format_has_its_own_page_with_all_its_stories(): void
    {
        config(['site.per_page' => 2]);
        foreach ([1, 2, 3] as $n) {
            $this->story('Matchday story '.$n, 'matchday', minutes: $n);
        }
        $other = $this->story('A story about a contract', 'behind-the-deal');
        $this->get('/football/matchday')->assertOk()->assertSeeInOrder(['Matchday story 1', 'Matchday story 2'])->assertDontSee('Matchday story 3')->assertDontSee($other->title)
            ->assertSee('<link rel="canonical" href="'.route('football.format', 'matchday').'">', false);
        $this->get('/football/matchday?page=2')->assertOk()->assertSee('Matchday story 3');
        $this->get('/football/matchday?page=9')->assertNotFound();
        $this->get('/football/latest')->assertOk()->assertSee('All stories')->assertSee('Matchday story 1');
    }

    public function test_reports_are_called_reports_and_every_sign_has_a_word_and_a_shape(): void
    {
        $report = $this->story('Northgate Athletic are said to want Dayo Testman', TransferMirror::RADAR, 'negotiations', ['player' => 'Dayo Testman', 'from' => 'Harbour Rovers', 'to' => 'Northgate Athletic']);
        $this->story('Something newer', 'matchday', minutes: 1);
        foreach (['/football', '/football/transfer-radar'] as $address) {
            $page = $this->get($address)->assertOk()->assertSee('These are reports, not confirmed deals.')->assertSee('Negotiations')->assertSee('tm-sign-negotiations', false);
            foreach (TransferMirror::STATUSES as [$word, $meaning]) {
                $page->assertSee($word)->assertSee($meaning);
            }
        }
        $this->get($report->url())->assertOk()->assertSee('This is a report, not a confirmed deal.')->assertSee('Negotiations')->assertSee('Harbour Rovers')->assertDontSee('DEAL SEALED!')
            ->assertDontSee('Shirt number')->assertDontSee('Fee');
        // On other pages the sign goes with the headline.
        $this->get('/sections/sports')->assertOk()->assertSee('tm-sign-negotiations', false);
        $other = $this->published($this->staff(), $this->section, ['title' => 'A story with a rumour beside it', 'kind' => 'news']);
        $this->assertStringContainsString('tm-sign-negotiations', \Illuminate\Support\Str::after((string) $this->get($other->url())->assertOk()->getContent(), 'Related reporting'));
        $shapes = [];
        foreach (array_keys(TransferMirror::SIGNS) as $status) {
            $shapes[] = trim(view('partials.transfer-shape', ['status' => $status])->render());
        }
        $this->assertCount(7, array_unique($shapes));
        $this->assertStringContainsString('aria-hidden="true"', $shapes[0]);
    }

    public function test_every_story_of_a_transfer_without_a_status_shows_report(): void
    {
        $sign = fn (string $title, array $deal = [], ?string $format = 'breaking-news') => $this->story($title, $format, deal: $deal)->fresh()->transferSign();
        foreach (['Dayo Testman joins Northgate Athletic', 'Northgate Athletic in bid to sign Dayo Testman', 'Northgate Athletic want Dayo Testman', 'Dayo Testman linked with Northgate Athletic', 'Transfer news of the day'] as $title) {
            $this->assertSame('report', $sign($title), $title);
        }
        $this->assertSame('report', $sign('A new home for Dayo Testman', ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic']));
        $this->assertSame('report', $sign('Northgate Athletic want Dayo Testman', format: null));
        $this->assertNull($sign('Rovers win the cup in the rain'));
        $this->assertNull($sign('Dayo Testman, 23, in the news', ['player' => 'Dayo Testman', 'age' => 23]));
        $elsewhere = $this->published($this->staff(), $this->sport, ['title' => 'Union signs a transfer deal with the state']);
        $this->assertNull($elsewhere->transferSign());
        $story = $this->story('Northgate Athletic want Dayo Testman', 'breaking-news', minutes: 3);
        foreach (['/football', '/latest', $story->url()] as $address) {
            $this->assertStringContainsString('tm-sign-report', (string) $this->get($address)->assertOk()->getContent(), $address);
        }
    }

    public function test_a_report_without_a_status_still_has_a_sign_wherever_its_headline_stands(): void
    {
        $bare = $this->story('Northgate Athletic are said to want Dayo Testman', TransferMirror::RADAR, minutes: 5);
        $newer = $this->story('Something newer', 'matchday', minutes: 1);
        // MariaDB's search finds only saved rows: FullTextSearchTest asks for the sign there.
        $search = \Illuminate\Support\Facades\DB::getDriverName() === 'sqlite' ? ['/search?q=Northgate'] : [];
        foreach (['/football', '/football/transfer-radar', '/sections/sports', '/latest', ...$search, $newer->url()] as $address) {
            $this->get($address)->assertOk()->assertSee($bare->title);
            $this->assertStringContainsString('tm-sign-report', (string) $this->get($address)->getContent(), $address);
        }
        $this->get($bare->url())->assertOk()->assertSee('tm-sign-report', false)->assertSee('This is a report, not a confirmed deal.');
    }

    public function test_the_bare_lists_of_headlines_print_the_sign(): void
    {
        $lists = [];
        foreach ([[TransferMirror::RADAR, null, 'tm-sign-report'], ['breaking-news', 'medical', 'tm-sign-medical'], ['deal-sealed', null, 'tm-sign-deal-sealed']] as $n => [$format, $status, $sign]) {
            $lists[$sign] = $this->story('A move that is told '.$n, $format, $status, minutes: 10 + $n);
        }
        foreach ($lists as $sign => $story) {
            $this->assertMatchesRegularExpression('~'.$story->title.'\s*<span class="tm-sign '.$sign.'~', view('partials.headline-ticker', ['headlines' => collect([$story->load('category')])])->render());
            $story->forceFill(['kind' => 'live'])->save();
        }
        $this->app['cache']->flush();
        $live = \Illuminate\Support\Str::betweenFirst((string) $this->get('/')->assertOk()->getContent(), 'id="breaking-title"', '</section>');
        foreach (array_keys($lists) as $sign) {
            $this->assertStringContainsString($sign, $live);
        }

        // "Most read" under a story.
        foreach ($lists as $story) {
            \Illuminate\Support\Facades\DB::table('article_views')->insert(['article_id' => $story->id, 'day' => now()->toDateString(), 'views' => 50, 'bot_views' => 0]);
        }
        $elsewhere = $this->published($this->staff(), $this->category('business'), ['title' => 'A bank opens a door']);
        $this->app['cache']->flush();
        $read = \Illuminate\Support\Str::betweenFirst((string) $this->get($elsewhere->url())->assertOk()->getContent(), 'id="most-read-title"', '</section>');
        foreach ($lists as $sign => $story) {
            $this->assertMatchesRegularExpression('~'.$story->title.'</a>\s*<span class="tm-sign '.$sign.'~', $read);
        }
    }

    public function test_an_unfinished_transfer_is_no_bare_link_inside_a_text(): void
    {
        $tags = [];
        foreach (['strikers', 'the-window'] as $slug) {
            $tags[] = \App\Models\Tag::query()->create(['name' => $slug, 'slug' => $slug])->id;
        }
        $rumour = $this->story('Northgate Athletic are said to want Dayo Testman', TransferMirror::RADAR);
        $sealed = $this->story('Northgate Athletic have Dayo Testman', 'deal-sealed', 'deal-sealed');
        $story = $this->story('How a club finds a striker', 'behind-the-deal', minutes: 1);
        $story->forceFill(['body' => implode("\n\n", array_fill(0, 12, str_repeat('A sentence about football. ', 12)))])->save();
        foreach ([$rumour, $sealed, $story] as $one) {
            $one->tags()->sync($tags);
        }
        $links = app(\App\Services\Seo\RelatedStories::class)->for($story->fresh());
        $this->assertSame([$sealed->id], $links['in_body']->pluck('id')->all());
        $this->assertSame([$rumour->id], $links['grid']->pluck('id')->all());
    }

    public function test_the_edit_form_shows_the_transfer_and_can_only_take_it_away(): void
    {
        $facts = ['player' => 'Dayo Testman', 'to' => 'Northgate Athletic', 'fee' => '€12 million'];
        $save = function (Article $story, array $more): \Illuminate\Testing\TestResponse {
            $story = $story->fresh();

            return $this->put(route('admin.update', $story), $more + ['category_id' => $story->category_id, 'title' => $story->title, 'excerpt' => $story->excerpt, 'body' => $story->body, 'body_format' => $story->body_format,
                'kind' => $story->kind->value, 'status' => $story->status->value, 'version' => $story->revision]);
        };
        $this->signIn($this->staff(Role::Owner));
        $sealed = $this->story('Northgate Athletic have Dayo Testman', 'deal-sealed', 'deal-sealed', $facts);
        $this->get(route('admin.edit', $sealed))->assertOk()->assertSeeInOrder(['The transfer', 'Deal Sealed', 'Deal sealed', 'Player', 'Dayo Testman', 'Fee', '€12 million'])->assertSee('name="remove_transfer"', false)->assertDontSee('name="transfer_status"', false);
        // An ordinary save keeps it, and nobody writes a status by hand.
        $save($sealed, ['transfer_status' => 'medical', 'football_format' => 'matchday'])->assertSessionHasNoErrors();
        $this->assertSame(['deal-sealed', 'deal-sealed', $facts], [$sealed->fresh()->football_format, $sealed->fresh()->transfer_status, $sealed->fresh()->deal()]);

        $save($sealed, ['remove_transfer' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [$sealed->fresh()->football_format, $sealed->fresh()->transfer_status, $sealed->fresh()->transfer_deal]);
        $this->get($sealed->fresh()->url())->assertOk()->assertDontSee('DEAL SEALED!')->assertDontSee('€12 million');
        $log = \App\Models\AuditLog::query()->where('event', 'article.updated')->orderByDesc('id')->first();
        $this->assertStringContainsString('deal-sealed', (string) json_encode($log->context));
        $this->assertStringContainsString('Dayo Testman', (string) json_encode($log->context, JSON_UNESCAPED_UNICODE));

        // A report stays among the reports, with the sign "Report".
        $report = $this->story('Northgate Athletic are said to want Dayo Testman', TransferMirror::RADAR, 'medical', $facts);
        $save($report, ['remove_transfer' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([TransferMirror::RADAR, null, null], [$report->fresh()->football_format, $report->fresh()->transfer_status, $report->fresh()->transfer_deal]);
        // Every other story has no such part.
        $this->get(route('admin.edit', $this->published($this->staff(), $this->category('business'))))->assertOk()->assertDontSee('remove_transfer');
    }

    public function test_a_sealed_deal_shows_its_facts_and_only_those_that_were_sent(): void
    {
        $deal = ['player' => 'Dayo <b>Testman</b>', 'from' => 'Harbour Rovers', 'to' => 'Northgate Athletic', 'fee' => '€12 million', 'shirt_number' => 9];
        $story = $this->story('Northgate Athletic sign Dayo Testman', TransferMirror::SEALED, 'deal-sealed', $deal);
        $this->get($story->url())->assertOk()->assertSee('DEAL SEALED!')->assertSeeInOrder(['Player', 'Dayo &lt;b&gt;Testman&lt;/b&gt;', 'From', 'Harbour Rovers', 'To', 'Northgate Athletic', 'Fee', '€12 million', 'Shirt number', '9'], false)
            ->assertDontSee('Nationality')->assertDontSee('not a confirmed deal');
        $this->get('/football/deal-sealed')->assertOk()->assertSee('DEAL SEALED!')->assertSee('€12 million');
        // Every other story page is as it was.
        $this->get($this->published($this->staff(), $this->category('business'))->url())->assertOk()->assertDontSee('transfer-mirror.css')->assertDontSee('tm-', false);
    }

    public function test_a_source_that_is_the_website_of_a_club_or_a_league_is_not_called_a_media_report(): void
    {
        $story = $this->story('Tobi Testman joins Example City', 'deal-sealed', 'deal-sealed', ['player' => 'Tobi Testman', 'to' => 'Example City']);
        foreach (['Club page' => 'https://www.arsenal.com/news/one', 'League page' => 'https://www.cafonline.com/news/two', 'Paper page' => 'https://paper.example.org/three', 'Trick page' => 'https://arsenal.com.example.org/four'] as $title => $url) {
            $story->sourceRecords()->create(['title' => $title, 'url' => $url, 'publisher' => 'Somebody', 'source_type' => 'media', 'position' => 1]);
        }
        $page = (string) preg_replace('/\s+/', ' ', strip_tags((string) $this->get($story->url())->assertOk()->getContent()));

        $this->assertMatchesRegularExpression('/Club page — Somebody \(Official website/', $page);
        $this->assertMatchesRegularExpression('/League page — Somebody \(Official website/', $page);
        $this->assertMatchesRegularExpression('/Paper page — Somebody \(Media report/', $page);
        $this->assertMatchesRegularExpression('/Trick page — Somebody \(Media report/', $page);
    }

    public function test_the_switch_hides_the_pages_the_links_and_the_front_places_but_not_the_story(): void
    {
        $story = $this->story('Harbour Rovers win the derby in the rain', 'matchday');
        $runner = $this->published($this->staff(), $this->sport, ['title' => 'A runner wins again']);
        $tag = \App\Models\Tag::query()->create(['name' => 'Nigeria', 'slug' => 'nigeria']);
        $story->tags()->sync([$tag->id]);
        $runner->tags()->sync([$tag->id]);
        $this->assertStringContainsString($story->title, (string) $this->get('/')->getContent());
        foreach (['/countries/nigeria', $runner->url()] as $address) {
            $this->get($address)->assertOk()->assertSee($story->title);
        }
        $this->getJson('/api/v1/articles')->assertOk()->assertSee($story->title);

        Setting::put(TransferMirror::SWITCH, false);
        foreach (['/football', '/football/matchday', '/sections/transfer-mirror', '/sections/transfer-mirror/feed.xml'] as $address) {
            $this->get($address)->assertNotFound();
        }
        foreach (['/', '/latest', '/sections/sports', '/sections', '/sections/sports/feed.xml', '/feed.xml', '/search?q=derby'] as $address) {
            $this->get($address)->assertOk()->assertDontSee($story->title)->assertDontSee('/football');
        }
        // Lists made by rule, by place and for other programs follow the switch as well; the story's own entry stays.
        config(['editorial_sections' => ['pitch' => ['title' => 'Pitch', 'description' => 'd', 'intro' => 'i', 'rules' => [['sections' => ['transfer-mirror', 'sports']]]]]]);
        $this->assertNotContains($story->id, \App\Support\EditorialSections::stories('pitch')->pluck('id')->all());
        config(['hubs' => ['pitch' => ['title' => 'Pitch', 'desk' => 'sports', 'rules' => [['sections' => ['transfer-mirror', 'sports']]]]]]);
        $this->assertNotContains($story->id, \App\Support\Hubs::stories('pitch')->pluck('id')->all());
        $this->get('/countries/nigeria')->assertOk()->assertDontSee($story->title);
        $this->get($runner->url())->assertOk()->assertDontSee($story->title);
        $this->getJson('/api/v1/articles')->assertOk()->assertSee($runner->title)->assertDontSee($story->title);
        $this->getJson('/api/v1/topics')->assertOk()->assertJsonPath('data.0.stories', 1);
        $this->getJson('/api/v1/articles/'.$story->slug)->assertOk()->assertSee($story->title);
        $this->assertStringNotContainsString('/football', $this->menu().$this->sitemap());
        $this->getJson('/api/v1/categories')->assertOk()->assertDontSee('transfer-mirror');
        $this->get($story->url())->assertOk()->assertSee($story->title)->assertDontSee('/football');
        $this->assertTrue(Article::query()->whereKey($story->id)->exists());

        Setting::put(TransferMirror::SWITCH, true);
        $this->get('/football')->assertOk()->assertSee($story->title);
    }

    public function test_the_switch_stands_in_the_office_and_is_on_by_default(): void
    {
        $owner = $this->signIn($this->staff(Role::Owner));
        $owner->get(route('admin.settings'))->assertOk()->assertSee('name="features__football" value="1" checked', false);
        $this->assertNull(Setting::get(TransferMirror::SWITCH));
        $this->assertTrue(TransferMirror::enabled());
        $this->put(route('admin.settings.update'), ['features__football' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse(Setting::get(TransferMirror::SWITCH));
        $this->put(route('admin.settings.update'), [])->assertSessionHasNoErrors();
        $this->assertFalse(Setting::get(TransferMirror::SWITCH), 'a form without the switch never opens it');
        $this->put(route('admin.settings.update'), ['features__football' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(Setting::get(TransferMirror::SWITCH));
    }
}
