<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Services\ContentCache;
use App\Services\HomePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Front page refresh (register item ENG-07): open editorial sections get a block of their own among the section
 * blocks (HomePage rule 6). A block appears only with stories not already on the page, so no story shows twice and
 * no block is ever empty; a section that has not opened has no block at all.
 */
class HomeEditorialBlocksTest extends TestCase
{
    use RefreshDatabase;

    private function section(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->first() ?? $this->category($slug);
    }

    public function test_an_open_section_gets_a_block_of_stories_not_shown_elsewhere_on_the_page(): void
    {
        $author = $this->staff();
        // Fill the top of the page (lead and twelve top stories) with newer news.
        foreach (range(1, 14) as $i) {
            $this->published($author, $this->section('health'), ['title' => 'Health news '.$i, 'publish_at' => now()->subMinutes($i)]);
        }
        // Three explainers in a section the front page has no block for: they can only appear in "Beyond the Headlines".
        $explainers = collect(range(1, 3))->map(fn ($i) => $this->published($author, $this->section('law'), [
            'title' => 'Explainer number '.$i.' on the courts', 'kind' => 'explainer', 'publish_at' => now()->subHours(2 + $i),
        ]));
        app(ContentCache::class)->bump();

        $page = $this->get('/')->assertOk()
            ->assertSee('<a href="'.route('section', 'beyond-the-headlines').'">Beyond the Headlines</a>', false)
            ->assertSee('data-area="Home: Beyond the Headlines"', false);
        $html = $page->getContent();
        foreach ($explainers as $explainer) {
            // Each story once: the card's headline link (the picture link repeats the address, hidden from readers).
            $this->assertSame(1, substr_count($html, '>'.e($explainer->title).'<'), $explainer->title);
        }
        // Sections that have not opened have no block.
        $this->assertStringNotContainsString('data-area="Home: Global Watch"', $html);
        $this->assertStringNotContainsString('data-area="Home: Science &amp; Innovation"', $html);

        $data = app(HomePage::class)->build();
        $ids = collect($data['editorial'])->flatMap(fn ($block) => $block['articles']->pluck('id'));
        $this->assertSame($ids->unique()->count(), $ids->count());
    }

    public function test_an_open_section_whose_stories_are_all_shown_above_has_no_block(): void
    {
        $author = $this->staff();
        // Three analyses: the section is open, but the top of the page shows all of them.
        foreach (range(1, 3) as $i) {
            $this->published($author, $this->section('business'), ['title' => 'Analysis '.$i, 'kind' => 'analysis']);
        }
        app(ContentCache::class)->bump();

        $this->get('/')->assertOk()->assertDontSee('data-area="Home: Beyond the Headlines"', false);
        $this->assertSame([], app(HomePage::class)->build()['editorial']);
    }
}
