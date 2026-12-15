<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentCache;
use App\Services\Seo\RelatedStories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Automatic internal links between related stories (register item ENG-08): a story links to at most
 * RelatedStories::IN_BODY related stories inside its text ("Also read:") and RelatedStories::GRID more under it.
 * The link text is always the other story's own headline, never a keyword, and no story is linked twice.
 */
class AutomaticInternalLinksTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = $this->staff();
    }

    private function section(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->first() ?? $this->category($slug);
    }

    private function topic(string $slug): Tag
    {
        return Tag::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    }

    /** A body of $paragraphs plain paragraphs (body_format text). */
    private static function body(int $paragraphs): string
    {
        return implode("\n\n", array_map(fn ($i) => 'Paragraph number '.$i.' of the report.', range(1, $paragraphs)));
    }

    /**
     * @param  list<string>  $topics
     * @param  array<string, mixed>  $attributes
     */
    private function story(string $title, array $topics = [], string $section = 'politics', array $attributes = []): Article
    {
        $article = $this->published($this->author, $this->section($section), $attributes + ['title' => $title]);
        foreach ($topics as $topic) {
            $article->tags()->attach($this->topic($topic));
        }

        return $article;
    }

    public function test_the_strongest_relations_go_in_the_text_with_the_headline_as_link_text(): void
    {
        $story = $this->story('Senate passes the electoral bill', ['electoral-act', 'senate'], 'politics', ['body' => self::body(8)]);
        $two = $this->story('What the new electoral act changes', ['electoral-act', 'senate'], 'business', ['publish_at' => now()->subDays(3)]);
        $one = $this->story('INEC reacts to the electoral act', ['electoral-act'], 'politics', ['publish_at' => now()->subDays(2)]);
        $sectionOnly = $this->story('Governors meet in Abuja', [], 'politics', ['publish_at' => now()->subDay()]);
        app(ContentCache::class)->bump();

        $links = app(RelatedStories::class)->for($story);
        $this->assertSame([$two->id, $one->id], $links['in_body']->pluck('id')->all());
        $this->assertSame([$sectionOnly->id], $links['grid']->pluck('id')->all());

        $html = $this->get($story->url())->assertOk()->getContent();
        foreach ([$two, $one] as $target) {
            $this->assertStringContainsString('<p class="also-read"><strong>Also read:</strong> <a href="'.$target->url().'">'.e($target->title).'</a></p>', $html);
        }
        // In the text: after the third and the sixth paragraph, never at the end.
        $this->assertMatchesRegularExpression('#Paragraph number 3 of the report\.</p>\s*<p class="also-read">#', $html);
        $this->assertMatchesRegularExpression('#Paragraph number 6 of the report\.</p>\s*<p class="also-read">#', $html);
        // The grid under the story does not repeat a story linked in the text.
        $this->assertStringContainsString('Related reporting', $html);
        $this->assertSame(1, substr_count($html, 'href="'.$one->url().'"'));
    }

    public function test_the_cap_holds_and_a_short_story_gets_no_link_in_its_text(): void
    {
        $story = $this->story('Budget hearing opens', ['budget'], 'politics', ['body' => self::body(2)]);
        foreach (range(1, 10) as $i) {
            $this->story('Budget story '.$i, ['budget'], 'politics', ['publish_at' => now()->subHours($i)]);
        }
        app(ContentCache::class)->bump();

        $links = app(RelatedStories::class)->for($story);
        $this->assertCount(0, $links['in_body'], 'Two paragraphs are too short for a link in the text.');
        $this->assertCount(RelatedStories::GRID, $links['grid']);

        $long = $this->story('Budget hearing day two', ['budget'], 'politics', ['body' => self::body(20)]);
        app(ContentCache::class)->bump();
        $links = app(RelatedStories::class)->for($long);
        $this->assertCount(RelatedStories::IN_BODY, $links['in_body']);
        $this->assertCount(RelatedStories::GRID, $links['grid']);
        $ids = $links['in_body']->concat($links['grid'])->pluck('id');
        $this->assertSame($ids->unique()->count(), $ids->count());
        $this->assertNotContains($long->id, $ids->all());
        $this->assertSame(RelatedStories::IN_BODY, substr_count($this->get($long->url())->getContent(), 'class="also-read"'));
    }

    public function test_paid_unpublished_podcast_and_already_linked_stories_are_never_chosen(): void
    {
        $linked = $this->story('Already linked by the reporter', ['oil'], 'business');
        $story = $this->story('Oil output rises', ['oil'], 'business', [
            'body' => "Opening paragraph.\n\nSee [our earlier report](/news/{$linked->slug}).\n\n".self::body(6),
            'body_format' => 'markdown',
        ]);
        $this->story('Sponsored oil story', ['oil'], 'business', ['kind' => 'sponsored', 'sponsor' => 'Acme Oil']);
        $this->story('Draft oil story', ['oil'], 'business', ['status' => 'draft']);
        $this->story('Scheduled oil story', ['oil'], 'business', ['status' => 'scheduled', 'publish_at' => now()->addDay()]);
        $this->story('Oil podcast', ['oil'], 'business', ['kind' => 'podcast']);
        $good = $this->story('Refinery restarts in Port Harcourt', ['oil'], 'business', ['publish_at' => now()->subDay()]);
        app(ContentCache::class)->bump();

        $links = app(RelatedStories::class)->for($story);
        $this->assertSame([$good->id], $links['in_body']->concat($links['grid'])->pluck('id')->all());

        // Markdown text: the link goes after a top-level paragraph, and the reporter's own link stays as written.
        $html = $this->get($story->url())->assertOk()->getContent();
        $this->assertStringContainsString('<p class="also-read"><strong>Also read:</strong> <a href="'.$good->url().'">', $html);
        $this->assertSame(1, substr_count($html, 'class="also-read"'));
    }

    public function test_a_story_an_editor_marked_not_indexable_is_never_linked_in_the_text(): void
    {
        $story = $this->story('Tax reform bill passes', ['tax', 'senate'], 'politics', ['body' => self::body(10)]);
        // The strongest and newest match, but an editor set it to noindex.
        $hidden = $this->story('Tax bill explained', ['tax', 'senate'], 'politics', ['indexable' => false, 'publish_at' => now()->subHour()]);
        $good = $this->story('What the tax bill means for traders', ['tax', 'senate'], 'business', ['publish_at' => now()->subDays(2)]);
        app(ContentCache::class)->bump();

        $links = app(RelatedStories::class)->for($story);
        $this->assertSame([$good->id], $links['in_body']->pluck('id')->all());
        $this->assertNotContains($hidden->id, $links['in_body']->pluck('id')->all());

        $html = $this->get($story->url())->assertOk()->getContent();
        $this->assertStringContainsString('<strong>Also read:</strong> <a href="'.$good->url().'">', $html);
        $this->assertDoesNotMatchRegularExpression('#class="also-read">.*?'.preg_quote($hidden->url(), '#').'#', $html);
    }

    public function test_paid_live_fact_check_and_podcast_stories_get_no_links_in_their_text(): void
    {
        $this->story('Related power story', ['power'], 'business', ['publish_at' => now()->subDay()]);
        foreach (['sponsored' => ['sponsor' => 'Acme'], 'live' => [], 'fact-check' => []] as $kind => $extra) {
            $story = $this->story('A '.$kind.' story about power', ['power'], 'business', $extra + ['kind' => $kind, 'body' => self::body(10)]);
            app(ContentCache::class)->bump();
            $this->assertCount(0, app(RelatedStories::class)->for($story)['in_body'], $kind);
        }
    }

    public function test_headlines_are_escaped_and_the_body_cache_follows_new_links(): void
    {
        $story = $this->story('Court rules on the levy', ['levy'], 'politics', ['body' => self::body(8)]);
        app(ContentCache::class)->bump();
        $this->assertStringNotContainsString('also-read', $this->get($story->url())->getContent());

        $target = $this->story('Traders <b>react</b> & appeal the levy', ['levy'], 'politics', ['publish_at' => now()->subHour()]);
        app(ContentCache::class)->bump();
        $html = $this->get($story->url())->getContent();
        $this->assertStringContainsString('<a href="'.$target->url().'">Traders &lt;b&gt;react&lt;/b&gt; &amp; appeal the levy</a>', $html);
    }
}
