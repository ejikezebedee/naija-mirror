<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\HomePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The short front page (owner's request of 2026-12-25): a running line of headlines from the section pages, and small section boxes. */
class HomeHeadlinesTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, int> $sections stories in each section, one minute apart */
    private function stories(array $sections, array $with = []): void
    {
        $author = $this->staff();
        $minute = 0;
        foreach ($sections as $slug => $count) {
            $category = $this->category($slug);
            foreach (range(1, $count) as $i) {
                $this->published($author, $category, $with + ['title' => ucfirst($slug).' news '.$i, 'slug' => $slug.'-'.$i, 'illustration' => 'city', 'publish_at' => now()->subMinutes(++$minute)]);
            }
        }
    }

    public function test_the_line_runs_the_newest_story_of_every_section_and_names_the_section(): void
    {
        $this->stories(['politics' => 3, 'africa' => 2, 'sports' => 2, 'business' => 1]);

        $this->assertSame(['politics-2', 'africa-1', 'sports-1', 'business-1'], app(HomePage::class)->build()['headlines']->pluck('slug')->all(), 'newest first, never the lead');
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('~<section class="ticker".*?</section>~s', $html, $line);
        $this->assertNotEmpty($line);
        $this->assertStringContainsString('data-ticker', $line[0]);
        $this->assertSame(4, substr_count($line[0], '<li>'));
        $this->assertStringContainsString('href="'.route('article', 'africa-1').'"', $line[0]);
        $this->assertStringContainsString('<b>Africa</b>', $line[0]);
        $this->assertMatchesRegularExpression('~<button type="button" [^>]*data-ticker-pause[^>]*hidden~', $line[0], 'a reader can stop it; the button works only with the script');
        $this->assertLessThan(strpos($html, 'news-block-top'), strpos($html, 'class="ticker"'), 'above the lead');
    }

    public function test_old_paid_retracted_and_hidden_sections_stay_out_of_the_line(): void
    {
        $this->stories(['politics' => 2, 'africa' => 2, 'sports' => 2, 'business' => 2, 'culture' => 1, 'health' => 1]);
        \App\Models\Article::query()->where('slug', 'africa-1')->update(['kind' => 'sponsored']);
        \App\Models\Article::query()->where('slug', 'culture-1')->update(['publish_at' => now()->subDays(8)]);
        \App\Models\Article::query()->where('slug', 'sports-1')->sole()->corrections()->create(['user_id' => $this->staff()->id, 'type' => 'retraction', 'note' => 'This story was wrong and is withdrawn.', 'published_at' => now()]);
        Setting::put('home.hidden_sections', ['business']);

        $this->assertSame(['politics-2', 'africa-2', 'sports-2', 'health-1'], app(HomePage::class)->build()['headlines']->pluck('slug')->all());
    }

    public function test_there_is_no_line_for_fewer_than_three_headlines(): void
    {
        $this->stories(['politics' => 2, 'africa' => 1]);
        $this->get('/')->assertOk()->assertDontSee('class="ticker"', false);
    }

    public function test_the_front_page_stays_short_and_leads_to_the_section_pages(): void
    {
        $this->stories(['health' => 12, 'politics' => 12, 'africa' => 12, 'world' => 12, 'sports' => 12]);
        $data = app(HomePage::class)->build();
        $this->assertSame(HomePage::TOP_SIDE, $data['briefing']->count());
        foreach ($data['sections'] as $block) {
            $this->assertLessThanOrEqual(3, $block['articles']->count());
        }
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('~<main.*?</main>~s', $html, $main);
        $this->assertLessThanOrEqual(45, substr_count($main[0], '<h3'), 'stories on the whole page');
        $this->assertMatchesRegularExpression('~data-area="Home: Politics">.*?<a class="block-more" href="'.preg_quote(route('politics'), '~').'">More Politics~s', $html);
        $this->assertStringNotContainsString('More from the Mirror', $html);
        // Nothing is lost: what the front page leaves out is on the section's own page.
        $this->get('/politics')->assertOk()->assertSee('Politics news 9');
    }

    public function test_a_bare_headline_still_says_paid_opinion_and_members_only(): void
    {
        config(['membership.gateway' => 'practice']);
        Setting::put('membership.price_month', 200000);
        $this->stories(['health' => 1, 'law' => 1, 'transport' => 1, 'agriculture' => 1, 'politics' => 3, 'business' => 1, 'africa' => 2]);
        \App\Models\Article::query()->where('slug', 'politics-2')->update(['kind' => 'sponsored']);
        \App\Models\Article::query()->where('slug', 'politics-3')->update(['members_only' => true]);
        \App\Models\Article::query()->where('slug', 'africa-1')->update(['kind' => 'opinion']);
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('~data-area="Home: Politics">.*?</section>~s', $html, $box);
        $this->assertMatchesRegularExpression('~Politics news 2</a></h3>\s*<span class="kind kind-sponsored">~', $box[0]);
        $this->assertMatchesRegularExpression('~Politics news 3</a></h3>\s*<span class="members-tag">~', $box[0]);
        preg_match('~<section class="ticker".*?</section>~s', $html, $line);
        $this->assertStringContainsString('<b>Opinion</b> Africa news 1', $line[0], 'an opinion never runs as plain news');
    }

    public function test_the_latest_list_labels_a_paid_story(): void
    {
        $this->stories(['law' => 10]);
        \App\Models\Article::query()->where('slug', 'law-6')->update(['kind' => 'sponsored']);
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('~<ol class="ranked-list".*?</ol>~s', $html, $list);
        $this->assertMatchesRegularExpression('~Law news 6</a>\s*<span class="kind kind-sponsored">~', $list[0]);
    }

    public function test_every_box_leads_to_a_page_that_holds_its_stories(): void
    {
        $this->stories(['health' => 1, 'law' => 1, 'transport' => 1, 'agriculture' => 1, 'politics' => 4, 'africa' => 4, 'opinion' => 1, 'business' => 3]);
        // Opinion pieces filed under another section stand in the Opinion box, so its page lists them too.
        \App\Models\Article::query()->whereIn('slug', ['law-1', 'transport-1'])->update(['kind' => 'opinion']);
        $sections = app(HomePage::class)->build()['sections'];
        $this->assertGreaterThanOrEqual(4, count($sections));
        foreach ($sections as $block) {
            $page = $this->get($block['category']->url())->assertOk();
            foreach ($block['articles'] as $story) {
                $page->assertSee($story->title);
            }
        }
        $this->get('/sections/opinion')->assertOk()->assertSee('Law news 1')->assertSee('Transport news 1')->assertSee('Opinion news 1');
    }

    public function test_a_fourth_and_fifth_pinned_story_still_show(): void
    {
        $this->stories(['health' => 8]);
        $ids = \App\Models\Article::query()->whereIn('slug', ['health-4', 'health-5', 'health-6', 'health-7', 'health-8'])->orderBy('slug')->pluck('id')->all();
        Setting::put('home.top_ids', $ids);
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('~aria-labelledby="cards-title".*?</section>~s', $html, $cards);
        $this->assertStringContainsString('Health news 7', $cards[0] ?? '');
        $this->assertStringContainsString('Health news 8', $cards[0]);
    }
}
