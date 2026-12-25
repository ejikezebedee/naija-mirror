<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Media;
use App\Services\ContentCache;
use App\Support\StoryCover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A story without a photograph shows its headline once (comparison of 2026-12-25): as a cover in the section's colour,
 * never as a drawn picture of the headline with the same headline under it. The drawn picture stays the link preview.
 */
class StoryCoverCardTest extends TestCase
{
    use RefreshDatabase;

    private function picture(string $licence = StoryCover::LICENCE, string $mime = 'image/png'): Media
    {
        $id = (string) \Illuminate\Support\Str::uuid();

        return Media::query()->forceCreate(['uuid' => $id, 'status' => Media::APPROVED, 'original_name' => 'a.png', 'mime' => $mime, 'size' => 10,
            'width' => 1600, 'height' => 900, 'sha256' => hash('sha256', $id), 'alt' => 'Alt text', 'credit' => 'Somebody', 'license' => $licence,
            'source_url' => $licence === StoryCover::LICENCE ? null : 'https://example.org/photo', 'uploaded_by' => $this->staff()->id,
            'variants' => [['format' => 'jpeg', 'width' => 1200, 'height' => 675, 'path' => "media/$id/1200.jpg"], ['format' => 'webp', 'width' => 1200, 'height' => 675, 'path' => "media/$id/1200.webp"]]]);
    }

    private function story(string $slug, ?Media $media, array $extra = [], string $section = 'politics'): Article
    {
        return $this->published($this->staff(), $this->category($section), $extra + ['title' => 'Title of '.$slug, 'slug' => $slug, 'lead_media_id' => $media?->id]);
    }

    public function test_a_drawn_cover_is_not_a_photograph(): void
    {
        $drawn = $this->story('drawn', $this->picture());
        $photo = $this->story('photo', $this->picture('CC BY 4.0', 'image/jpeg'));
        $none = $this->story('none', null);

        $this->assertNull($drawn->photo());
        $this->assertNull($none->photo());
        $this->assertSame($photo->lead_media_id, $photo->photo()?->id);
        $this->assertSame([false, true, false], [$drawn->hasPicture(), $photo->hasPicture(), $none->hasPicture()]);
        $this->assertTrue($this->story('old-drawing', null, ['illustration' => 'city'])->hasPicture());
    }

    public function test_a_section_page_shows_the_headline_once_as_a_cover(): void
    {
        foreach (range(1, 6) as $i) {
            $this->story("card-$i", $i % 2 ? $this->picture() : null, ['publish_at' => now()->subHours($i)]);
        }
        $html = $this->get(route('politics'))->assertOk()->getContent();
        $main = substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main'));

        $this->assertStringNotContainsString('<img', $main, 'no drawn headline and no "no photograph" card');
        $this->assertSame(2, substr_count($main, 'class="news-card is-cover tone-nigeria"'));
        $this->assertSame(3, substr_count($main, 'class="lb-side-story is-cover tone-nigeria"'));
        $this->assertStringContainsString('lead-block no-media', $main);
        foreach (range(1, 6) as $i) {
            $this->assertSame(1, substr_count($main, 'href="'.route('article', "card-$i").'"'), "card-$i is linked once");
        }
    }

    public function test_each_part_of_the_world_has_its_own_colour(): void
    {
        foreach (['africa' => 'africa', 'world' => 'world', 'igbo' => 'igbo', 'business' => 'work', 'culture' => 'arts', 'sports' => 'sport', 'health' => 'work', 'politics' => 'nigeria'] as $section => $tone) {
            $this->assertSame($tone, $this->story('tone-'.$section, null, [], $section)->coverTone(), $section);
        }
        $child = $this->category('asia');
        $child->forceFill(['parent_id' => $this->category('world')->id])->save();
        $this->assertSame('world', $this->published($this->staff(), $child, ['slug' => 'in-asia'])->fresh(['category.parent'])->coverTone());
        $css = (string) file_get_contents(public_path('assets/network.css'));
        foreach (['africa', 'world', 'igbo', 'movements', 'work', 'arts', 'sport'] as $tone) {
            $this->assertStringContainsString('.tone-'.$tone.'{', $css);
        }
    }

    public function test_the_story_page_goes_straight_to_the_text_without_a_photograph(): void
    {
        $drawn = $this->story('drawn-page', $this->picture());
        $page = $this->get($drawn->url())->assertOk();
        $page->assertDontSee('lead-figure', false)->assertDontSee('/storage/media/'.$drawn->leadMedia->uuid.'/1200.webp', false);
        $this->assertMatchesRegularExpression('~<meta property="og:image" content="[^"]+'.$drawn->leadMedia->uuid.'~', $page->getContent(), 'the drawn cover stays the link preview');
        $this->get($this->story('photo-page', $this->picture('CC BY 4.0', 'image/jpeg'))->url())->assertOk()->assertSee('lead-figure', false);
        $this->get($this->story('no-page', null)->url())->assertOk()->assertDontSee('no photograph is available');
    }

    public function test_a_real_photograph_leads_the_front_page_before_a_drawn_cover(): void
    {
        $this->story('newer-drawn', $this->picture(), ['publish_at' => now()->subMinutes(5)], 'nigeria');
        $this->story('older-photo', $this->picture('CC BY 4.0', 'image/jpeg'), ['publish_at' => now()->subHours(3)], 'nigeria');
        app(ContentCache::class)->bump();
        $this->assertSame('older-photo', app(\App\Services\HomePage::class)->build()['lead']?->slug);
    }

    public function test_a_section_page_opens_with_a_photograph_among_its_four_newest(): void
    {
        $this->story('first-drawn', $this->picture(), ['publish_at' => now()->subMinutes(5)]);
        $this->story('opinion-photo', $this->picture('CC BY 4.0', 'image/jpeg'), ['publish_at' => now()->subMinutes(10), 'kind' => 'opinion']);
        $this->story('third-photo', $this->picture('CC BY 4.0', 'image/jpeg'), ['publish_at' => now()->subMinutes(15)]);
        $html = $this->get(route('politics'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<h2 class="lead-title"><a href="[^"]*/third-photo"~', $html, 'news with a photograph, not opinion');
        $this->assertLessThan(strpos($html, 'Title of opinion-photo'), strpos($html, 'Title of first-drawn'), 'the others keep their order');
    }

    public function test_related_reporting_stands_before_the_comments(): void
    {
        \App\Models\Setting::put('features.comments', true);
        $story = $this->story('with-related', null, ['comments_enabled' => true]);
        $this->story('another', null, ['publish_at' => now()->subHour()]);
        $html = $this->get($story->url())->assertOk()->getContent();
        $related = strpos($html, 'data-area="Related reporting"');
        $comments = strpos($html, 'id="comments"');
        $this->assertNotFalse($related);
        $this->assertNotFalse($comments);
        $this->assertLessThan($comments, $related);
    }
}
