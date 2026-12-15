<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use App\Services\Seo\SitemapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Follow-up to the SEO programme: accurate update dates, story photos in the image sitemap, Discover readiness. */
class SeoDiscoverImagesTest extends TestCase
{
    use RefreshDatabase;

    private function media(User $by, int $width, string $status = Media::APPROVED, ?string $alt = 'A photo', string $tag = 'x'): Media
    {
        return Media::create([
            'uuid' => (string) Str::uuid(), 'status' => $status, 'original_name' => $tag.'.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => $width, 'height' => (int) round($width * 9 / 16), 'sha256' => hash('sha256', $tag), 'alt' => $alt,
            'credit' => 'Staff', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $by->id,
            'variants' => [['format' => 'jpeg', 'width' => $width, 'height' => (int) round($width * 9 / 16), 'path' => "media/$tag/$width.jpg"]],
        ]);
    }

    /** @return array<string, array<string, mixed>> sitemap entries of the shard holding the stories, by address */
    private function articleEntries(): array
    {
        $entries = iterator_to_array(app(SitemapService::class)->shard('articles-0'), false);

        return array_column($entries, null, 'loc');
    }

    public function test_a_story_edited_before_it_was_published_reports_its_publication_as_its_last_change(): void
    {
        config(['site.indexable' => true]);
        $this->travelTo(now()->startOfMinute());
        $published = now()->subHour();
        // Written and last edited the day before, published (scheduled) an hour ago.
        $story = $this->published($this->staff(), null, ['slug' => 'scheduled-story', 'publish_at' => $published, 'first_published_at' => $published,
            'content_updated_at' => now()->subDay()]);

        $this->assertSame($published->toAtomString(), $story->modifiedAt()->toAtomString());
        $this->assertSame($published->toAtomString(), $this->articleEntries()[$story->url()]['lastmod']);
        $index = collect(app(SitemapService::class)->index())->keyBy('name');
        $this->assertSame($published->toAtomString(), $index['articles-0']['lastmod']);
        $this->assertSame($published->toAtomString(), $index['pages']['lastmod']);
        $this->get('/news/scheduled-story')->assertOk()
            ->assertSee('<meta property="article:modified_time" content="'.$published->toAtomString().'">', false)
            ->assertDontSee(now()->subDay()->toAtomString(), false);
    }

    public function test_a_story_changed_after_publication_reports_the_change(): void
    {
        config(['site.indexable' => true]);
        $this->travelTo(now()->startOfMinute());
        $story = $this->published($this->staff(), null, ['slug' => 'updated-story', 'publish_at' => now()->subDay(), 'first_published_at' => now()->subDay(),
            'content_updated_at' => now()->subHour()]);

        $this->assertSame(now()->subHour()->toAtomString(), $this->articleEntries()[$story->url()]['lastmod']);
        $this->assertSame(now()->subHour()->toAtomString(), collect(app(SitemapService::class)->index())->keyBy('name')['articles-0']['lastmod']);
        $this->get('/news/updated-story')->assertOk()
            ->assertSee('<meta property="article:modified_time" content="'.now()->subHour()->toAtomString().'">', false);
    }

    public function test_the_image_sitemap_lists_the_approved_photos_a_story_shows_and_no_others(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $lead = $this->media($editor, 1600, tag: 'lead');
        $inline = $this->media($editor, 1200, tag: 'inline');
        $staged = $this->media($editor, 1200, Media::STAGING, tag: 'staged');
        $story = $this->published($editor, null, ['slug' => 'photo-story', 'lead_media_id' => $lead->id, 'body_format' => 'markdown',
            'body' => "Text.\n\n![Inline](media:{$inline->id})\n\n![Again](media:{$inline->id})\n\n![Lead again](media:{$lead->id})\n\n![Staged](media:{$staged->id})\n\n![Gone](media:999999)"]);
        $plain = $this->published($editor, null, ['slug' => 'plain-story', 'body_format' => 'text', 'body' => "Text mentioning (media:{$inline->id})."]);

        $entries = $this->articleEntries();
        $this->assertSame([$lead->url(1600), $inline->url(1600)], array_column($entries[$story->url()]['images'], 'loc'));
        $this->assertArrayNotHasKey('images', $entries[$plain->url()], 'only markdown bodies show media photos');

        $xml = $this->get('/sitemaps/articles-0.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<image:loc>'.$inline->url(1600).'</image:loc>', $xml);
        $this->assertStringNotContainsString('media/staged/', $xml);
        $this->assertSame(1, substr_count($xml, '<image:loc>'.$lead->url(1600).'</image:loc>'), 'each photo once');
    }

    public function test_the_seo_page_counts_discover_readiness_from_recent_stories_and_lists_the_ones_to_fix(): void
    {
        $editor = $this->staff();
        $this->published($editor, null, ['title' => 'Large photo with alt', 'lead_media_id' => $this->media($editor, 1600, tag: 'a')->id]);
        $this->published($editor, null, ['title' => 'Narrow photo story', 'lead_media_id' => $this->media($editor, 800, tag: 'b')->id]);
        $this->published($editor, null, ['title' => 'Photo without alt', 'lead_media_id' => $this->media($editor, 1400, alt: null, tag: 'c')->id]);
        $this->published($editor, null, ['title' => 'Story with no photo']);
        // Not counted: older than the window, kept out of Google, or a draft.
        $this->published($editor, null, ['title' => 'Old story', 'publish_at' => now()->subDays(40), 'first_published_at' => now()->subDays(40)]);
        $this->published($editor, null, ['title' => 'Kept out of Google', 'indexable' => false]);
        $this->article($editor, null, ['title' => 'Draft story']);

        $summary = app(\App\Services\Seo\DiscoverReadiness::class)->summary();
        $this->assertSame([4, 3, 2, 2, 3], [$summary['stories'], $summary['with_photo'], $summary['large_photo'], $summary['photo_with_alt'], $summary['needs_work_total']]);

        $html = $this->signIn($editor)->get('/admin/seo')->assertOk()->getContent();
        // The panel only (the page's article findings table below lists every public story).
        $this->assertSame(1, preg_match('~<div class="panel" id="discover-readiness">(.*?)</div>~s', $html, $panel));
        $panel = $panel[1];
        $this->assertStringContainsString('Google Discover readiness', $panel);
        foreach (['<strong>4</strong> stories', '<strong>3</strong> with an approved lead photo', '<strong>2</strong> with a lead photo at least 1,200 px wide',
            '<strong>2</strong> with alt text', 'Stories to fix (3)'] as $line) {
            $this->assertStringContainsString($line, $panel);
        }
        $this->assertMatchesRegularExpression('~Narrow photo story</a> · Lead photo is 800 px wide \(Discover asks for at least 1200 px\)\.~', $panel);
        $this->assertMatchesRegularExpression('~Photo without alt</a> · Lead photo has no alt text\.~', $panel);
        $this->assertMatchesRegularExpression('~Story with no photo</a> · No approved lead photo\.~', $panel);
        foreach (['Large photo with alt', 'Old story', 'Kept out of Google', 'Draft story'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel);
        }
    }

    public function test_the_discover_panel_says_so_when_there_are_no_recent_stories(): void
    {
        $this->signIn($this->staff())->get('/admin/seo')->assertOk()
            ->assertSee('No stories open to Google were published in the last 30 days.');
    }
}
