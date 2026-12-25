<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Setting;
use App\Services\ContentCache;
use App\Services\HomePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LaunchReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_front_page_is_a_welcome_not_a_wall_of_empty_sections(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('The Naija Mirror is getting ready to publish', $html);
        $this->assertStringNotContainsString('preparing its first edition', $html);
        $this->assertStringNotContainsString('No stories published yet', $html);
        $this->assertStringNotContainsString('Most read this week', $html);
        $this->assertSame(0, substr_count($html, 'class="story-grid'));
    }

    public function test_front_page_shows_only_sections_with_stories_and_never_repeats_an_article(): void
    {
        $editor = $this->staff();
        $business = $this->category('business');
        $sports = $this->category('sports');
        $this->category('science');
        // 2026-12-12 (block front page): the top block now holds the lead plus 12 stories and "Featured" is gone, so
        // this test publishes 20 stories (was 12) for a section block to remain, and no longer reads 'featured'.
        foreach (range(1, 10) as $i) {
            $this->published($editor, $business, ['title' => "Business story $i", 'slug' => "business-$i", 'publish_at' => now()->subHours(20 + $i)]);
        }
        foreach (range(1, 10) as $i) {
            $this->published($editor, $sports, ['title' => "Sports story $i", 'slug' => "sports-$i", 'publish_at' => now()->subMinutes($i)]);
        }
        // Three older stories in a section without a front-page block: with no readership they fill "Latest".
        $law = $this->category('law'); // no front-page block, and in no editorial section (config/editorial_sections.php)
        foreach (range(1, 3) as $i) {
            $this->published($editor, $law, ['title' => "Law story $i", 'slug' => "law-$i", 'publish_at' => now()->subDays(3)->subMinutes($i)]);
        }

        $data = app(HomePage::class)->build();
        // "Latest" (shown when there is no real readership) counts too: it never repeats a story from above. The newest
        // Law story sits beside the lead (one story per section there, HomePage rule 4), the rest are Latest.
        $this->assertSame('law-1', $data['briefing']->take(HomePage::TOP_SIDE)->pluck('slug')->last());
        $this->assertSame(['sports-6', 'sports-7', 'sports-8', 'sports-9', 'sports-10'], $data['latest']->pluck('slug')->all());
        $ids = collect([$data['lead']])->merge($data['briefing'])
            ->merge(collect($data['sections'])->flatMap(fn ($s) => $s['articles']))->merge($data['latest'])
            ->merge(collect($data['editorial'])->flatMap(fn ($e) => $e['articles']))->pluck('id');
        $this->assertSame($ids->count(), $ids->unique()->count(), 'no article appears twice');
        // Since 2026-12-25 the front page is short on purpose: the lead, three beside it, two boxes of three, five latest.
        $this->assertSame(15, $ids->count());
        $this->get('/sections/business')->assertOk()->assertSee('Business story 9');

        $slugs = collect($data['sections'])->map(fn ($s) => $s['category']->slug)->all();
        $this->assertContains('business', $slugs);
        $this->assertNotContains('science', $slugs, 'sections without stories are hidden');

        $this->get('/')->assertOk()->assertSee('Business story 3')->assertSee('More Business');
    }

    public function test_section_order_is_configurable_and_validated(): void
    {
        $owner = $this->staff(Role::Owner);
        $editor = $this->staff();
        foreach (['business', 'sports'] as $slug) {
            $category = $this->category($slug);
            // 14 each (was 7): the block front page's top block takes 13 stories before the section blocks.
            foreach (range(1, 14) as $i) {
                $this->published($editor, $category, ['slug' => "$slug-$i", 'publish_at' => now()->subMinutes($i + ($slug === 'sports' ? 0 : 100))]);
            }
        }

        $this->signIn($owner)->put('/admin/settings', ['home__sections' => "sports\nbusiness"])->assertSessionHasNoErrors();
        app(ContentCache::class)->bump();
        $slugs = collect(app(HomePage::class)->build()['sections'])->map(fn ($s) => $s['category']->slug)->all();
        $this->assertSame(['sports', 'business'], $slugs);

        $this->put('/admin/settings', ['home__sections' => "sports\nnot-a-section"])->assertSessionHasErrors('home__sections');
    }

    public function test_most_read_needs_real_human_readers_and_ignores_bots(): void
    {
        $editor = $this->staff();
        $articles = collect(range(1, 4))->map(fn ($i) => $this->published($editor, null, ['title' => "Story $i", 'slug' => "story-$i"]));
        $day = now()->toDateString();
        // Bot-only traffic does not count.
        foreach ($articles as $article) {
            DB::table('article_views')->insert(['article_id' => $article->id, 'day' => $day, 'views' => 50, 'bot_views' => 50]);
        }
        $this->assertTrue(app(HomePage::class)->build()['trending']->isEmpty());

        DB::table('article_views')->where('article_id', $articles[2]->id)->update(['views' => 90, 'bot_views' => 10]);
        DB::table('article_views')->where('article_id', $articles[0]->id)->update(['views' => 60, 'bot_views' => 10]);
        DB::table('article_views')->where('article_id', $articles[3]->id)->update(['views' => 55, 'bot_views' => 50]);

        $trending = app(HomePage::class)->build()['trending'];
        $this->assertSame(['story-3', 'story-1', 'story-4'], $trending->pluck('slug')->all());
    }

    public function test_live_coverage_is_flagged_on_the_front_page(): void
    {
        $this->published($this->staff(), null, ['title' => 'Election night live', 'slug' => 'election-live', 'kind' => 'live']);

        $this->get('/')->assertOk()->assertSee('breaking-title', false)->assertSee('Election night live');
    }

    public function test_brand_assets_icons_and_default_share_image(): void
    {
        foreach (['brand/logo.png', 'brand/logo.webp', 'brand/logo-dark.webp', 'brand/og-default.jpg', 'brand/apple-touch-icon.png', 'brand/icon-512.png', 'favicon.ico', 'site.webmanifest'] as $file) {
            $this->assertFileExists(public_path($file));
        }
        $this->assertSame([1200, 630], array_slice(getimagesize(public_path('brand/og-default.jpg')), 0, 2));

        $html = $this->get('/about')->assertOk()->getContent();
        $this->assertStringContainsString('brand/logo.png', $html);
        $this->assertStringContainsString('brand/logo-dark', $html);
        $this->assertStringContainsString('rel="icon"', $html);
        $this->assertStringContainsString('rel="manifest"', $html);
        $this->assertStringContainsString('property="og:image" content="'.asset('brand/og-default.jpg').'"', $html);

        $schema = $this->get('/')->getContent();
        $this->assertStringContainsString('"logo":{"@type":"ImageObject","url":"'.asset('brand/logo.png').'"', $schema);
    }

    public function test_sponsored_and_affiliate_content_is_disclosed_and_its_links_are_nofollow(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $this->published($editor, null, [
            'slug' => 'paid-feature', 'kind' => 'sponsored', 'sponsor' => 'Example Bank', 'body_format' => 'markdown',
            'body' => 'Read the [offer](https://partner.example/offer) today.',
        ]);
        $this->published($editor, null, ['slug' => 'gadget-review', 'affiliate_links' => true, 'body_format' => 'markdown', 'body' => 'Buy it [here](https://shop.example/item).']);

        $paid = $this->get('/news/paid-feature')->assertOk()->assertSee('paid for by')->assertSee('Example Bank')->getContent();
        $this->assertMatchesRegularExpression('~<a rel="[^"]*nofollow[^"]*" href="https://partner\.example/offer"~', $paid);
        $this->assertStringContainsString('AdvertiserContentArticle', $paid);

        $review = $this->get('/news/gadget-review')->assertOk()->assertSee('contains affiliate links')->getContent();
        $this->assertMatchesRegularExpression('~<a rel="[^"]*nofollow[^"]*" href="https://shop\.example/item"~', $review);

        $this->get('/news-sitemap.xml')->assertOk()->assertDontSee('paid-feature')->assertSee('gadget-review');
    }

    public function test_sponsored_article_needs_a_sponsor_name_in_the_editor(): void
    {
        $editor = $this->staff();
        $category = $this->category();
        $this->signIn($editor)->post('/admin/articles', [
            'category_id' => $category->id, 'title' => 'Partner story', 'excerpt' => 'Summary', 'body' => 'Body text',
            'body_format' => 'text', 'kind' => 'sponsored', 'status' => 'draft',
        ])->assertSessionHasErrors('sponsor');
        $this->assertSame(0, Article::query()->count());
    }

    public function test_affiliate_flag_hashes_the_same_from_forms_and_the_database(): void
    {
        // Approvals are bound to a content hash; a flag read back as 0/"1" must not look like a change.
        $this->assertSame(Article::fieldsHash(['affiliate_links' => true]), Article::fieldsHash(['affiliate_links' => '1']));
        $this->assertSame(Article::fieldsHash(['affiliate_links' => false]), Article::fieldsHash(['affiliate_links' => 0]));
        $this->assertSame(Article::fieldsHash(['affiliate_links' => '0']), Article::fieldsHash([]));
        $this->assertNotSame(Article::fieldsHash(['affiliate_links' => true]), Article::fieldsHash([]));
    }

    public function test_articles_offer_share_links_without_third_party_scripts(): void
    {
        $article = $this->published($this->staff(), null, ['title' => 'Budget & you', 'slug' => 'budget-and-you']);

        $html = $this->get('/news/budget-and-you')->assertOk()->getContent();
        $url = rawurlencode($article->url());
        // Text shares and "copy" carry the short /s/ link since 2026-12-12 (SocialShareTest), WhatsApp with the summary since 2026-12-25; Facebook keeps the canonical one.
        $short = \App\Support\ShortLink::url($article);
        $this->assertStringContainsString('https://wa.me/?text='.rawurlencode("*Budget & you*\n\nSummary\n\nRead more: ".$short).'"', $html);
        $this->assertStringContainsString('https://www.facebook.com/sharer/sharer.php?u='.$url, $html);
        $this->assertStringContainsString('data-copy-link="'.$short.'"', $html);
        preg_match_all('~<script[^>]+src="([^"]+)"~', $html, $scripts);
        foreach ($scripts[1] as $src) {
            $this->assertStringStartsWith(url('/'), $src, 'only first-party scripts load');
        }
    }

    public function test_ads_txt_is_served_only_when_configured(): void
    {
        $this->get('/ads.txt')->assertNotFound();
        Setting::put('commercial.ads_txt', "google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0\r\n");
        $this->get('/ads.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSeeText('google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0');
    }
}
