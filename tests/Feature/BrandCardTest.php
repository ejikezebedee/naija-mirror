<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Category;
use App\Services\Editorial\ArticleWorkflow;
use App\Support\ShareCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The section card in the image slots of a story without a photo (owner, 2026-12-12: "a lot of already published news
 * has no cover image"): text and brand only, says there is no photograph, one palette for the light and dark site; never offered as the story's
 * picture to social networks, search engines or the public API.
 */
class BrandCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_story_without_an_image_is_shown_as_a_headline_never_as_the_section_card(): void
    {
        $article = $this->story();
        $card = route('brand-card', 'business');
        $this->assertSame($card, $article->imageUrl());
        $this->assertNull($article->ownImageUrl());
        $this->assertTrue($article->usesBrandCard());

        $page = $this->get('/news/'.$article->slug)->assertOk();
        // Since 2026-12-25 the text follows the headline at once: no "no photograph" card on pages.
        $page->assertDontSee('src="'.$card.'"', false);
        $page->assertDontSee('no photograph is available for this story');
        // Social networks get the story's headline card (ShareCard), search engines no picture: never this card.
        $page->assertDontSee('<meta property="og:image" content="'.$card.'"', false);
        $page->assertSee('<meta property="og:image" content="'.ShareCard::url($article).'"', false);
        $this->assertStringNotContainsString('/cards/', (string) json_encode($this->schemaImages($page->getContent())));
        $this->getJson('/api/v1/articles/'.$article->slug)->assertOk()->assertJsonPath('data.image', null);

        // The section page leads with its headline as a panel, without the card.
        $this->get($article->category->url())->assertOk()->assertDontSee('src="'.$card.'"', false)->assertSee('lead-block no-media', false);
    }

    public function test_the_card_is_text_only_independent_of_the_device_theme_and_escaped(): void
    {
        Category::query()->create(['slug' => 'arts-culture', 'name' => 'Arts & <Culture>', 'description' => 'x']);
        $response = $this->get('/cards/arts-culture.svg')->assertOk();
        $this->assertStringStartsWith('image/svg+xml', (string) $response->headers->get('Content-Type'));
        $this->assertSame("default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $svg = $response->getContent();
        $this->assertStringContainsString('Arts &amp; &lt;Culture&gt;', $svg);
        $this->assertStringContainsString('No photograph is available for this story', $svg);
        // Review finding: an <img> cannot see the site's Theme setting, so the card never follows the device's setting
        // (prefers-color-scheme) instead; it has one palette that reads on the light and the dark site.
        $this->assertStringNotContainsString('prefers-color-scheme', $svg);
        $this->assertStringContainsString('.bg{fill:#0a3d20}', $svg);
        $this->assertDoesNotMatchRegularExpression('/<script|<image|href=|url\(/i', $svg);
        $this->assertNotFalse(simplexml_load_string($svg), 'well-formed XML');

        $this->get('/cards/no-such-section.svg')->assertNotFound();
        $this->get('/cards/Bad_Name.svg')->assertNotFound();
    }

    public function test_a_story_with_an_illustration_keeps_it(): void
    {
        $article = $this->story(['illustration' => 'city']);
        $this->assertFalse($article->usesBrandCard());
        $this->assertSame(asset('assets/city.svg'), $article->imageUrl());
        $this->get('/news/'.$article->slug)->assertOk()->assertSee('Illustration · The Naija Mirror')
            // Social apps do not show SVG, so the share preview uses the story's headline card, a JPEG (ShareCard).
            ->assertSee('<meta property="og:image" content="'.ShareCard::url($article).'"', false)
            ->assertDontSee('<meta property="og:image" content="'.asset('assets/city.svg').'"', false);
    }

    private function story(array $extra = []): Article
    {
        config(['newsroom.independent_approval' => false]); // single-editor mode: the editor publishes directly
        $category = Category::query()->firstOrCreate(['slug' => 'business'], ['name' => 'Business', 'description' => 'Business news.']);

        return app(ArticleWorkflow::class)->create($this->staff(Role::Editor), $extra + [
            'category_id' => $category->id, 'title' => 'Markets steady as traders wait for the central bank',
            'excerpt' => 'Prices moved little on Monday.', 'body' => str_repeat('Traders waited for the decision. ', 40), 'body_format' => 'markdown',
            'kind' => 'news', 'status' => 'published', 'indexable' => true, 'comments_enabled' => true,
        ])->load('category');
    }

    /** @return list<mixed> the image values of the page's JSON-LD blocks */
    private function schemaImages(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);

        return array_map(fn ($json) => json_decode($json, true)['image'] ?? null, $m[1]);
    }
}
