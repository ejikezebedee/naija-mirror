<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Services\ContentCache;
use App\Support\RelativeTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The front page as blocks and the two-row header (owner's request of 2026-12-12: "Take a look how news platform is
 * been structured please follow the method"): lead block, four cards, five headlines, section blocks only for
 * sections with stories, "Most read" only from real readers (else "Latest"), the second header row per section,
 * and section pages with the same lead block.
 */
class FrontPageLayoutTest extends TestCase
{
    use RefreshDatabase;

    private function world(): Category
    {
        $world = $this->category('world');
        foreach (['asia', 'americas'] as $slug) {
            $this->category($slug)->forceFill(['parent_id' => $world->id])->save();
        }
        app(ContentCache::class)->bump();

        return $world;
    }

    /** @return string the HTML between the opening tag matched by $open and its closing </section> */
    private function block(string $html, string $open): string
    {
        $this->assertMatchesRegularExpression('~'.$open.'~', $html, $open);
        preg_match('~'.$open.'(.*?)</section>~s', $html, $m);

        return $m[1] ?? '';
    }

    public function test_the_front_page_is_laid_out_in_blocks_from_real_stories(): void
    {
        $editor = $this->staff();
        $politics = $this->category('politics');
        $africa = $this->category('africa');
        $this->category('business'); // no stories: its block must not appear
        // 16 Africa stories: the lead and the 12 top stories, and three left for the Africa block.
        foreach (range(1, 16) as $i) {
            $this->published($editor, $africa, ['title' => "Africa story $i", 'slug' => "africa-$i", 'excerpt' => "Africa summary $i", 'publish_at' => now()->subMinutes($i * 10)]);
        }
        foreach (range(1, 6) as $i) {
            $this->published($editor, $politics, ['title' => "Politics story $i", 'slug' => "politics-$i", 'excerpt' => "Politics summary $i", 'publish_at' => now()->subDays(1)->subMinutes($i)]);
        }
        $this->published($editor, $politics, ['title' => 'Senate <script>alert(1)</script> vote', 'slug' => 'escaped', 'publish_at' => now()->subDays(2)]);

        $html = $this->get('/')->assertOk()->getContent();

        // Lead block: the newest story as lead (h2), three beside it.
        $top = $this->block($html, '<section class="news-block news-block-top"[^>]*>');
        $this->assertStringContainsString('<h2 class="lead-title"><a href="'.route('article', 'africa-1').'">Africa story 1</a></h2>', $top);
        $this->assertStringContainsString('Africa summary 1', $top);
        $this->assertSame(3, substr_count($top, 'class="lb-side-story"'));
        // Row of four cards, then five text headlines.
        $cards = $this->block($html, '<section class="news-block" aria-labelledby="cards-title"[^>]*>');
        $this->assertSame(4, substr_count($cards, 'class="news-card"'));
        $this->assertStringContainsString('Africa story 5', $cards);
        $this->assertStringContainsString('Africa summary 5', $cards);
        $headlines = $this->block($html, '<section class="news-block" aria-labelledby="headlines-title"[^>]*>');
        $this->assertSame(5, substr_count($headlines, '<li>'));
        $this->assertStringNotContainsString('<img', $headlines);
        // Meta line: relative time in <time datetime>, then the section, linked.
        $this->assertMatchesRegularExpression('~<time datetime="[^"]+" title="[^"]+">50 mins ago</time><span aria-hidden="true"> \| </span><span class="sr">, </span><a href="'.preg_quote($africa->url(), '~').'">Africa</a>~', $cards);

        // Section blocks only for sections with stories (the rest of Africa and Politics); a small uppercase label.
        $this->assertStringContainsString('<h2 class="block-label" id="block-politics"><a href="'.route('politics').'">Politics</a></h2>', $html);
        $this->assertStringContainsString('id="block-africa"', $html);
        $this->assertStringNotContainsString('id="block-business"', $html);
        $politicsBlock = $this->block($html, '<section class="news-block" aria-labelledby="block-politics"[^>]*>');
        $this->assertStringContainsString('<h3 class="lead-title">', $politicsBlock);
        $this->assertStringContainsString('class="card-row"', $politicsBlock, 'seven politics stories: lead, three beside, three cards');

        // No real readership yet: the numbered list is "Latest", never "Most read".
        $this->assertStringContainsString('<h2 class="block-label" id="ranked-title">Latest</h2>', $html);
        $this->assertStringNotContainsString('Most read', $html);
        $ranked = $this->block($html, '<section class="news-block ranked"[^>]*>');
        $this->assertSame(10, substr_count($ranked, '<li>'));

        // Everything escaped; the newsletter band uses the existing sign-up route.
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('Senate &lt;script&gt;alert(1)&lt;/script&gt; vote', $html);
        $this->assertMatchesRegularExpression('~<section class="wrap newsletter newsletter-band" id="newsletter"[^>]*>.*action="'.preg_quote(route('newsletter.subscribe'), '~').'"~s', $html);
        // Images below the lead are lazy.
        $this->assertDoesNotMatchRegularExpression('~class="news-card".*?<img(?![^>]*loading="lazy")~s', $html);
    }

    public function test_most_read_appears_only_with_real_human_readers(): void
    {
        $editor = $this->staff();
        $stories = collect(range(1, 4))->map(fn ($i) => $this->published($editor, null, ['title' => "Read story $i", 'slug' => "read-$i", 'publish_at' => now()->subHours($i)]));
        foreach ($stories as $i => $story) {
            DB::table('article_views')->insert(['article_id' => $story->id, 'day' => now()->toDateString(), 'views' => 10 + $i * 10, 'bot_views' => 0]);
        }

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<h2 class="block-label" id="ranked-title">Most read</h2>', $html);
        $ranked = $this->block($html, '<section class="news-block ranked"[^>]*>');
        $this->assertLessThan(strpos($ranked, 'Read story 1'), strpos($ranked, 'Read story 4'), 'most readers first');
    }

    public function test_the_second_header_row_follows_the_section(): void
    {
        $editor = $this->staff();
        $world = $this->world();
        $this->category('africa');
        $this->category('accountability');
        $politics = $this->category('politics');
        $this->category('elections', $politics);
        $this->category('sports');
        app(ContentCache::class)->bump();
        $story = $this->published($editor, Category::query()->where('slug', 'asia')->firstOrFail(), ['title' => 'Asia story', 'slug' => 'asia-story']);

        $row = function (string $path, string $key): string {
            $html = $this->get($path)->assertOk()->getContent();
            preg_match('~<ul class="nav-row nav-secondary"[^>]*data-nav-sub="'.$key.'">(.*?)</ul>~s', $html, $m);
            $this->assertNotEmpty($m, $path.' shows the "'.$key.'" second row');

            return $m[1];
        };

        // Front page: the news regions, in order.
        $home = $row('/', 'home');
        preg_match_all('~>([^<]+)</a>~', $home, $labels);
        $this->assertSame(['Nigeria', 'Africa', 'Asia', 'Americas', 'Autonomist Movements', 'Accountability'], $labels[1]);
        // World: Asia and Americas; an article filed in Asia keeps World current.
        $worldRow = $row('/sections/world', 'world');
        $this->assertStringContainsString('href="'.route('section', 'asia').'"', $worldRow);
        $this->assertStringContainsString('href="'.route('section', 'americas').'"', $worldRow);
        $row($story->url(), 'world');
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('section', 'asia'), '~').'"\s+class="is-active" aria-current="page">~', $row('/sections/asia', 'world'));
        // Politics: its topics and the political database.
        $politicsRow = $row('/politics', 'politics');
        $this->assertStringContainsString('href="'.route('politics.data').'"', $politicsRow);
        $this->assertStringContainsString('Elections', $politicsRow);

        // The active row-1 item is marked (underlined in the accent colour by the stylesheet).
        $html = $this->get('/sections/world')->getContent();
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote($world->url(), '~').'"\s+class="is-active" aria-current="page">World</a>~', $html);
        // Sport has no sub-sections: no second row, Sport still current.
        $sport = $this->get('/sections/sports')->getContent();
        $this->assertStringNotContainsString('nav-secondary', $sport);
        $this->assertMatchesRegularExpression('~class="is-active" aria-current="page">Sport</a>~', $sport);
        // The footer repeats the main sections in one row.
        $this->assertMatchesRegularExpression('~<nav aria-label="Footer sections" class="footer-sections">.*'.preg_quote(route('section', 'sports'), '~').'~s', $sport);
        // No JavaScript menu any more.
        $this->assertStringNotContainsString('nav-toggle', $sport);
        $this->assertStringNotContainsString('nav-menu-button', $sport);
    }

    public function test_section_pages_open_with_the_lead_block_and_keep_pagination(): void
    {
        config(['site.per_page' => 6]);
        $editor = $this->staff();
        $politics = $this->category('politics');
        foreach (range(1, 8) as $i) {
            $this->published($editor, $politics, ['title' => "Politics item $i", 'slug' => "politics-item-$i", 'publish_at' => now()->subHours($i)]);
        }

        $page = $this->get('/politics')->assertOk()->getContent();
        $top = $this->block($page, '<section class="news-block news-block-top"[^>]*>');
        $this->assertStringContainsString('<h2 class="lead-title"><a href="'.route('article', 'politics-item-1').'">Politics item 1</a></h2>', $top);
        $this->assertSame(3, substr_count($top, 'class="lb-side-story"'));
        $more = $this->block($page, '<section class="news-block" aria-labelledby="listing-more-title">');
        $this->assertSame(2, substr_count($more, 'class="news-card"'));
        $this->assertStringContainsString('rel="next"', $page);

        // Page 2: the card grid only.
        $second = $this->get('/politics?page=2')->assertOk()->getContent();
        $this->assertStringNotContainsString('news-block-top', $second);
        $this->assertSame(2, substr_count($second, 'class="news-card"'));
    }

    public function test_relative_times_read_like_a_news_site(): void
    {
        $now = Carbon::parse('2026-12-12 12:00:00', 'UTC');
        $this->assertSame('Just now', RelativeTime::format($now->copy()->subSeconds(20), $now));
        $this->assertSame('1 min ago', RelativeTime::format($now->copy()->subMinute(), $now));
        $this->assertSame('9 mins ago', RelativeTime::format($now->copy()->subMinutes(9), $now));
        $this->assertSame('2 hrs ago', RelativeTime::format($now->copy()->subHours(2)->subMinutes(5), $now));
        $this->assertSame('3 days ago', RelativeTime::format($now->copy()->subDays(3), $now));
        $this->assertSame('1 Dec 2026', RelativeTime::format(Carbon::parse('2026-12-01 10:00:00', 'UTC'), $now));
    }
}
