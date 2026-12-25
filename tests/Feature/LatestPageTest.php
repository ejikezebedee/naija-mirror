<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Latest news" (comparison of 2026-12-25): every story in the order it was published, by day, with its time. */
class LatestPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_every_section_newest_first_under_its_day(): void
    {
        $this->travelTo(now()->setTimezone('Africa/Lagos')->setTime(15, 0));
        $by = $this->staff();
        $this->published($by, $this->category('politics'), ['title' => 'Early today', 'slug' => 'early', 'publish_at' => now()->subHours(3)]);
        $this->published($by, $this->category('sports'), ['title' => 'Just now', 'slug' => 'just', 'publish_at' => now()->subMinutes(4)]);
        $this->published($by, $this->category('world'), ['title' => 'From yesterday', 'slug' => 'yesterday', 'publish_at' => now()->subDay()]);
        $this->article($by, $this->category('world'), ['title' => 'Not published', 'slug' => 'hidden']);

        $page = $this->get('/latest')->assertOk()->assertSee('<h1>Latest news</h1>', false)->assertDontSee('Not published');
        $page->assertSeeInOrder(['Today', 'Just now', 'Early today', 'Yesterday', 'From yesterday']);
        $html = $page->getContent();
        $this->assertSame(3, substr_count($html, 'class="story-row '));
        $this->assertMatchesRegularExpression('~<time datetime="[^"]+"[^>]*>12:00</time>~', $html, 'the time in Nigeria');
        $page->assertSee('<link rel="canonical" href="'.route('latest').'">', false);
    }

    public function test_it_has_pages_and_an_unknown_page_is_not_found(): void
    {
        config(['site.per_page' => 2]);
        $by = $this->staff();
        foreach (range(1, 3) as $i) {
            $this->published($by, $this->category('politics'), ['title' => "Item $i", 'slug' => "item-$i", 'publish_at' => now()->subMinutes($i)]);
        }
        $this->get('/latest')->assertOk()->assertSee('rel="next"', false)->assertDontSee('Item 3');
        $this->get('/latest?page=2')->assertOk()->assertSee('Item 3');
        $this->get('/latest?page=9')->assertNotFound();
        $this->get('/latest?page=abc')->assertNotFound();
    }

    public function test_the_front_page_and_the_menu_lead_to_it(): void
    {
        $by = $this->staff();
        $this->published($by, $this->category('politics'), ['slug' => 'one']);
        $html = $this->get('/')->assertOk()->getContent();
        $header = substr($html, 0, (int) strpos($html, '</header>'));
        $this->assertStringContainsString('href="'.route('latest').'"', $header);
        $this->assertMatchesRegularExpression('~href="'.preg_quote(route('latest'), '~').'"\s+class="is-active" aria-current="page"~', $this->get('/latest')->assertOk()->getContent());
    }

    public function test_it_is_in_the_sitemap_once_there_is_news(): void
    {
        config(['site.indexable' => true]);
        $this->assertStringNotContainsString(route('latest'), $this->get('/sitemaps/pages.xml')->getContent());
        $this->published($this->staff(), $this->category('politics'));
        app(\App\Services\ContentCache::class)->bump();
        $this->assertStringContainsString('<loc>'.route('latest').'</loc>', $this->get('/sitemaps/pages.xml')->assertOk()->getContent());
    }

    public function test_an_empty_site_says_so(): void
    {
        $this->get('/latest')->assertOk()->assertSee('No published articles yet.')->assertSee('noindex', false);
    }
}
