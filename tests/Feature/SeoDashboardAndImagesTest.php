<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Register item ENG-08: the SEO page works from real data only (Search Console rows when they exist, counts of the
 * site's own stories, sections and links; never an estimate), and image SEO and Discover items PR #75 left open:
 * feed items carry the story photo (Discover's Follow feature reads feeds), a story names its section's feed, and
 * structured data offers only photos large enough for Google (at least 50,000 pixels).
 */
class SeoDashboardAndImagesTest extends TestCase
{
    use RefreshDatabase;

    private function media(User $by, int $width, string $tag = 'x', ?int $height = null): Media
    {
        $height ??= (int) round($width * 9 / 16);

        return Media::create([
            'uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => $tag.'.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => $width, 'height' => $height, 'sha256' => hash('sha256', $tag), 'alt' => 'Traders at a market in Onitsha',
            'credit' => 'Staff', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $by->id,
            'variants' => [['format' => 'jpeg', 'width' => $width, 'height' => $height, 'path' => "media/$tag/$width.jpg"]],
        ]);
    }

    /** @return array<string, mixed> the story's NewsArticle node of its structured data */
    private function articleNode(Article $story): array
    {
        $graph = app(\App\Services\Seo\SchemaBuilder::class)->article($story->fresh(['leadMedia', 'category.parent', 'author', 'tags', 'sourceRecords', 'liveUpdates', 'factCheck']))['@graph'];

        return collect($graph)->first(fn ($node) => str_ends_with((string) ($node['@id'] ?? ''), '#article'));
    }

    private function section(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->first() ?? $this->category($slug);
    }

    public function test_without_google_data_the_seo_page_says_so_and_shows_no_figures(): void
    {
        $this->signIn($this->staff(Role::Editor));
        $this->get(route('admin.seo'))->assertOk()
            ->assertSee('Search performance')
            ->assertSee('No Search Console data has been received yet.')
            ->assertDontSee('Average position');
    }

    public function test_search_console_rows_are_summed_with_their_dates_and_freshness(): void
    {
        $fetched = now()->subHours(5)->startOfMinute();
        foreach ([[3, 10, 100, 4.0], [2, 30, 300, 8.0]] as [$daysAgo, $clicks, $impressions, $position]) {
            DB::table('search_console_daily')->insert([
                'date' => now()->subDays($daysAgo)->toDateString(), 'page_hash' => sha1('/p'.$daysAgo), 'page' => '/p'.$daysAgo,
                'clicks' => $clicks, 'impressions' => $impressions, 'ctr' => $clicks / $impressions, 'position' => $position, 'fetched_at' => $fetched,
            ]);
        }
        // Older than the 28-day window: not counted.
        DB::table('search_console_daily')->insert(['date' => now()->subDays(60)->toDateString(), 'page_hash' => sha1('old'), 'page' => '/old',
            'clicks' => 999, 'impressions' => 9999, 'ctr' => 0.1, 'position' => 1, 'fetched_at' => $fetched]);

        $this->signIn($this->staff(Role::Editor));
        $this->get(route('admin.seo'))->assertOk()
            ->assertSee('<strong>40</strong> clicks', false)
            ->assertSee('<strong>400</strong> impressions', false)
            // Click rate 40 / 400; average position weighted by impressions: (4 * 100 + 8 * 300) / 400 = 7.0.
            ->assertSee('<strong>10.0%</strong> click rate', false)
            ->assertSee('<strong>7.0</strong> average position', false)
            ->assertSee(now()->subDays(3)->format('j M Y').' to '.now()->subDays(2)->format('j M Y'))
            ->assertDontSee('999');
    }

    public function test_the_seo_page_counts_editorial_sections_and_automatic_links_from_the_stories(): void
    {
        $author = $this->staff();
        $topic = Tag::query()->create(['slug' => 'budget', 'name' => 'Budget']);
        foreach (range(1, 3) as $i) {
            $this->published($author, $this->section('science'), ['title' => 'Science '.$i])->tags()->attach($topic);
        }
        $this->published($author, $this->section('sports'), ['title' => 'Unrelated sports story']);
        app(ContentCache::class)->bump();

        $this->signIn($this->staff(Role::Editor));
        $this->get(route('admin.seo'))->assertOk()
            ->assertSee('Editorial sections')
            ->assertSeeInOrder(['Science &amp; Innovation', '3', 'Open'], false)
            ->assertSeeInOrder(['Global Watch', '0', 'Not open yet'], false)
            ->assertSee('Automatic internal links')
            // Of the four newest stories, the three science stories have related stories; the sports one has none.
            ->assertSee('<strong>3</strong> of the newest 4 stories show related stories', false)
            ->assertSee('<strong>1</strong> without any related story', false);
    }

    public function test_feed_items_carry_the_story_photo_and_nothing_for_stories_without_one(): void
    {
        // Feeds list stories only while the site is open to search engines (FeedController).
        config(['site.indexable' => true]);
        $author = $this->staff();
        $photo = $this->media($author, 1600, 'feed');
        $with = $this->published($author, $this->section('business'), ['title' => 'Market story with a photo', 'lead_media_id' => $photo->id]);
        $without = $this->published($author, $this->section('business'), ['title' => 'Story without a photo', 'publish_at' => now()->subHour()]);

        $xml = $this->get(route('feed'))->assertOk()->getContent();
        $this->assertStringContainsString('xmlns:media="http://search.yahoo.com/mrss/"', $xml);
        $this->assertStringContainsString('<media:content url="'.$photo->url(1200).'" medium="image" type="image/jpeg"', $xml);
        $feed = simplexml_load_string($xml);
        $this->assertNotFalse($feed, 'The feed is well-formed XML.');
        $items = [];
        foreach ($feed->channel->item as $item) {
            $items[(string) $item->title] = count($item->children('http://search.yahoo.com/mrss/'));
        }
        $this->assertSame(1, $items[$with->title]);
        $this->assertSame(0, $items[$without->title]);
    }

    public function test_a_heavy_photo_keeps_its_full_width_in_the_feed(): void
    {
        config(['site.indexable' => true]);
        \Illuminate\Support\Facades\Storage::fake('public');
        $photo = $this->media($this->staff(), 1600, 'heavy');
        $photo->update(['variants' => array_map(fn (int $w) => ['format' => 'jpeg', 'width' => $w, 'height' => (int) ($w * 9 / 16), 'path' => "media/{$photo->uuid}/{$w}.jpg"], [800, 1200])]);
        foreach ([800 => 100_000, 1200 => 340_000] as $width => $bytes) {
            \Illuminate\Support\Facades\Storage::disk('public')->put("media/{$photo->uuid}/{$width}.jpg", str_repeat('x', $bytes));
        }
        $story = $this->published($this->staff(), $this->section('business'), ['lead_media_id' => $photo->id]);
        $this->assertNotSame($photo->url(1200), \App\Support\ShareImage::forArticle($story)->url, 'a chat gets a lighter copy');
        $this->assertStringContainsString('<media:content url="'.$photo->url(1200).'"', (string) $this->get(route('feed'))->assertOk()->getContent());
    }

    public function test_a_story_names_its_section_feed_for_discover_follow(): void
    {
        $story = $this->published($this->staff(), $this->section('business'), ['title' => 'Follow me']);
        $this->get($story->url())->assertOk()
            ->assertSee('<link rel="alternate" type="application/rss+xml" title="Business | '.config('app.name').'" href="'.route('section.feed', 'business').'">', false);
    }

    public function test_structured_data_offers_only_photos_of_at_least_fifty_thousand_pixels(): void
    {
        $author = $this->staff();
        $small = $this->media($author, 240, 'small'); // 240 x 135 = 32,400 pixels
        $story = $this->published($author, $this->section('business'), ['title' => 'Small photo story', 'lead_media_id' => $small->id]);
        $this->assertArrayNotHasKey('image', $this->articleNode($story));

        $large = $this->media($author, 1600, 'large');
        $story->update(['lead_media_id' => $large->id]);
        $this->assertSame(1600, $this->articleNode($story)['image'][0]['width']);
    }

    public function test_the_orphan_note_says_what_it_counts(): void
    {
        $author = $this->staff();
        $this->published($author, $this->section('business'), ['title' => 'Nobody links here']);
        $this->signIn($this->staff(Role::Editor));
        $this->get(route('admin.seo'))->assertOk()
            ->assertSee('No other story links here in its text (automatic links are not counted).');
    }
}
