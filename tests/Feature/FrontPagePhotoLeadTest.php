<?php

namespace Tests\Feature;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\Setting;
use App\Models\User;
use App\Services\ContentCache;
use App\Services\HomePage;
use App\Services\Newsroom\DrawnCovers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The automatic lead prefers a story with its own photograph (HomePage rule 2, 2026-12-17): on a phone the lead is the
 * first thing a reader sees, and a lead without a photo shows the "No photograph" section card. Only within the window
 * the lead already uses (the last HOME_DESK_LEAD_HOURS hours); editors' choices are kept; no story leaves the page.
 */
class FrontPagePhotoLeadTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editor = $this->staff();
    }

    private function photo(string $status = Media::APPROVED): Media
    {
        return Media::create([
            'uuid' => (string) Str::uuid(), 'status' => $status, 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 1600, 'height' => 900, 'sha256' => Str::random(64), 'alt' => 'Delegates at a party primary',
            'credit' => 'Staff', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $this->editor->id,
            'variants' => [['format' => 'jpeg', 'width' => 1200, 'height' => 675, 'path' => 'media/x/1200.jpg']],
        ]);
    }

    private function story(Category $category, string $title, int $minutesAgo, ?Media $photo = null, ArticleKind $kind = ArticleKind::News): Article
    {
        return $this->published($this->editor, $category, ['title' => $title, 'slug' => Str::slug($title),
            'publish_at' => now()->subMinutes($minutesAgo), 'first_published_at' => now()->subMinutes($minutesAgo),
            'lead_media_id' => $photo?->id, 'kind' => $kind->value]);
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        return app(HomePage::class)->build();
    }

    /**
     * Every story id the front page shows (lead, rows, section and editorial blocks, lists).
     *
     * @param  array<string, mixed>  $page
     * @return list<int>
     */
    private function shownIds(array $page): array
    {
        $ids = $page['lead'] ? [$page['lead']->id] : [];
        foreach (['live', 'homeDesk', 'briefing', 'latest'] as $list) {
            array_push($ids, ...$page[$list]->pluck('id')->all());
        }
        foreach ([...$page['sections'], ...$page['editorial']] as $block) {
            array_push($ids, ...$block['articles']->pluck('id')->all());
        }

        return $ids;
    }

    public function test_the_newest_home_story_with_a_photo_leads_and_the_one_it_passes_keeps_its_place(): void
    {
        $igbo = $this->category('igbo');
        $noPhoto = $this->story($igbo, 'Ohanaeze meets governors in Enugu', 20);
        $withPhoto = $this->story($igbo, 'Anambra assembly passes budget', 120, $this->photo());
        $world = $this->story($this->category('world'), 'Summit opens in Geneva', 5, $this->photo());

        $page = $this->build();
        $this->assertSame($withPhoto->id, $page['lead']->id, 'the Nigeria and South-East rule still decides, and within it the photo first');
        $this->assertNotNull($page['lead']->ownImageUrl(), 'a real photo, not the section card');
        $this->assertContains($noPhoto->id, $page['homeDesk']->pluck('id')->all(), 'the story it passed over stays in the row under the lead');
        $this->assertContains($world->id, $this->shownIds($page));
    }

    public function test_without_a_recent_home_story_the_newest_story_with_a_photo_of_the_last_day_leads(): void
    {
        $world = $this->category('world');
        $newest = $this->story($world, 'Summit opens in Geneva', 10);
        $photo = $this->story($world, 'Floods close roads in Jakarta', 300, $this->photo());
        // An unapproved photo is not a photo readers see.
        $staged = $this->story($world, 'Elections called in Peru', 30, $this->photo('staged'));

        $page = $this->build();
        $this->assertSame($photo->id, $page['lead']->id);
        $shown = $this->shownIds($page);
        $this->assertContains($newest->id, $shown, 'no story leaves the page');
        $this->assertContains($staged->id, $shown);
        $this->assertSame(count($shown), count(array_unique($shown)), 'no story twice');
    }

    public function test_an_older_photo_story_is_never_pulled_up_and_editors_choices_stand(): void
    {
        $world = $this->category('world');
        $newest = $this->story($world, 'Summit opens in Geneva', 10);
        $old = $this->story($world, 'Floods close roads in Jakarta', 60 * (HomePage::HOME_DESK_LEAD_HOURS + 6), $this->photo());

        $this->assertSame($newest->id, $this->build()['lead']->id, 'outside the window: the newest story, as before');

        // A recent home story without a photo still leads over an international story with one (rule 2's order).
        $home = $this->story($this->category('igbo'), 'Ohanaeze meets governors in Enugu', 30);
        $this->story($world, 'Floods spread to Bandung', 40, $this->photo());
        $this->assertSame($home->id, $this->build()['lead']->id);

        // The editors' chosen lead stays the lead, photo or not.
        Setting::put('home.lead_id', $newest->id, $this->editor->id);
        $this->assertSame($newest->id, $this->build()['lead']->id);
        $this->assertContains($old->id, $this->shownIds($this->build()));
    }

    public function test_a_sponsored_or_opinion_story_with_a_photo_is_never_lifted_over_newer_news(): void
    {
        // Review of feature/google-ready, finding 1: paid and opinion pieces usually carry a photo, news often does not.
        $world = $this->category('world');
        $news = $this->story($world, 'Summit opens in Geneva', 10);
        $paid = $this->story($world, 'A message from our sponsor', 600, $this->photo(), ArticleKind::Sponsored);
        $column = $this->story($world, 'Why the summit will fail', 300, $this->photo(), ArticleKind::Opinion);

        $page = $this->build();
        $this->assertSame($news->id, $page['lead']->id, 'all stories: the newest news leads, not the paid or opinion piece');
        $shown = $this->shownIds($page);
        $this->assertContains($paid->id, $shown, 'no story leaves the page');
        $this->assertContains($column->id, $shown);

        // The same in the Nigeria and South-East branch.
        $igbo = $this->category('igbo');
        $home = $this->story($igbo, 'Ohanaeze meets governors in Enugu', 20);
        $this->story($igbo, 'Sponsored: Enugu trade fair', 120, $this->photo(), ArticleKind::Sponsored);
        $this->story($igbo, 'Opinion: the South-East needs a port', 90, $this->photo(), ArticleKind::Opinion);
        $this->assertSame($home->id, $this->build()['lead']->id, 'home stories: the newest news leads');

        // A news-type story with a photo is still preferred over the paid and opinion pieces.
        $withPhoto = $this->story($igbo, 'Anambra assembly passes budget', 200, $this->photo(), ArticleKind::Analysis);
        $this->assertSame($withPhoto->id, $this->build()['lead']->id);
    }

    public function test_a_story_with_a_graphic_of_our_own_is_not_lifted_like_one_with_a_photo(): void
    {
        $category = $this->category('nigeria');
        $newest = $this->story($category, 'Newest story without a picture', 5);
        $graphic = $this->photo();
        $older = $this->story($category, 'Older story with a picture', 30, $graphic);
        $this->assertSame($older->id, $this->build()['lead']->id);
        foreach (['', ', with a photo under CC BY 4.0'] as $photo) {
            $graphic->forceFill(['license' => DrawnCovers::GRAPHIC.$photo])->save();
            $this->assertSame($newest->id, $this->build()['lead']->id);
        }
    }

    public function test_the_front_page_shows_the_photo_lead_first(): void
    {
        $world = $this->category('world');
        $this->story($world, 'Summit opens in Geneva', 10);
        $this->story($world, 'Floods close roads in Jakarta', 300, $this->photo());
        app(ContentCache::class)->bump();

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Summit opens in Geneva'), strpos($html, 'Floods close roads in Jakarta'), 'the photo lead comes first on the page');
        $this->assertStringContainsString('Summit opens in Geneva', $html);
    }
}
