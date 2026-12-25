<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\Tag;
use App\Services\ContentCache;
use App\Services\HomePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The front page's written placement rules (audit brief of 2026-12-13, P1 item 8 and P2 item 11; App\Services\HomePage):
 * the "Nigeria & South East" row under the lead, the side stories spread across sections, the automatic lead, and the
 * editors' picks for the new row. International coverage keeps its places.
 */
class FrontPagePlacementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.page_cache' => true]); // switched on (off by default and in the general run)
    }

    /** @return string the HTML of the section that opens with $open, up to its </section> */
    private function block(string $html, string $open): string
    {
        $this->assertMatchesRegularExpression('~'.$open.'~', $html, $open);
        preg_match('~'.$open.'(.*?)</section>~s', $html, $m);

        return $m[1] ?? '';
    }

    public function test_nigeria_and_south_east_row_sits_under_the_lead_and_world_news_stays(): void
    {
        $editor = $this->staff();
        $world = $this->category('world');
        $movements = $this->category('autonomist-movements');
        $igbo = $this->category('igbo');
        $southEast = $this->category('south-east', $igbo);
        $nigeria = Tag::create(['name' => 'Nigeria', 'slug' => 'nigeria']);
        // The newest stories are international (as in the audited edition): a busy movements desk and world news.
        foreach (range(1, 5) as $i) {
            $this->published($editor, $movements, ['title' => "Movement story $i", 'slug' => "movement-$i", 'publish_at' => now()->subMinutes($i)]);
        }
        foreach (range(1, 3) as $i) {
            $this->published($editor, $world, ['title' => "World story $i", 'slug' => "world-$i", 'publish_at' => now()->subMinutes(10 + $i)]);
        }
        $this->published($editor, $this->category('africa'), ['title' => 'Africa story', 'slug' => 'africa-1', 'publish_at' => now()->subHours(2)]);
        $this->published($editor, $this->category('business'), ['title' => 'Business story', 'slug' => 'business-1', 'publish_at' => now()->subHours(3)]);
        // Home stories, older: one tagged Nigeria (filed in World), two in the Igbo section and its South-East sub-section.
        $this->published($editor, $world, ['title' => 'Senate passes budget', 'slug' => 'senate-budget', 'publish_at' => now()->subDays(2)])->tags()->attach($nigeria);
        $this->published($editor, $igbo, ['title' => 'Ohanaeze meets governors', 'slug' => 'ohanaeze', 'publish_at' => now()->subDays(2)->subMinute()]);
        $this->published($editor, $southEast, ['title' => 'Enugu road reopens', 'slug' => 'enugu-road', 'publish_at' => now()->subDays(2)->subMinutes(2)]);
        app(ContentCache::class)->bump();

        $html = $this->get('/')->assertOk()->getContent();

        // No home story in the last day: the lead is the newest story; the three beside it come from three different
        // sections, never two from the movements desk.
        $top = $this->block($html, '<section class="news-block news-block-top"[^>]*>');
        $this->assertStringContainsString('Movement story 1', $top);
        preg_match_all('~<article class="lb-side-story[^"]*">.*?</article>~s', $top, $side);
        $this->assertCount(3, $side[0]);
        $this->assertSame(0, substr_count(implode('', $side[0]), 'Movement story'), 'the lead is from the movements desk, so the side list is not');
        foreach (['World story 1', 'Africa story', 'Business story'] as $title) {
            $this->assertStringContainsString($title, implode('', $side[0]), 'one each from World, Africa and Business');
        }

        // Nigeria & South East: right after the lead block, the three home stories, newest first.
        $desk = $this->block($html, '<section class="news-block home-desk"[^>]*>');
        $this->assertLessThan(strpos($html, 'id="ranked-title"'), strpos($html, 'class="news-block home-desk"'));
        $this->assertStringContainsString('Nigeria &amp; South East', $desk);
        $this->assertStringContainsString('href="'.route('country', 'nigeria').'"', $desk);
        $this->assertSame(3, preg_match_all('~class="news-card[ "]~', $desk));
        $this->assertLessThan(strpos($desk, 'Ohanaeze meets governors'), strpos($desk, 'Senate passes budget'));
        $this->assertLessThan(strpos($desk, 'Enugu road reopens'), strpos($desk, 'Ohanaeze meets governors'));

        // International coverage is still on the page, each story once.
        foreach (range(1, 5) as $i) {
            $this->assertSame(1, substr_count($html, '>Movement story '.$i.'<'), "movement-$i once");
        }
        foreach (range(1, 3) as $i) {
            $this->assertSame(1, substr_count($html, '>World story '.$i.'<'), "world-$i once");
        }
    }

    public function test_a_recent_home_story_becomes_the_automatic_lead_and_an_editors_choice_still_wins(): void
    {
        $editor = $this->staff(Role::Editor);
        $world = $this->category('world');
        $igbo = $this->category('igbo');
        $this->published($editor, $world, ['title' => 'Newest world story', 'slug' => 'world-new', 'publish_at' => now()->subMinutes(5)]);
        $home = $this->published($editor, $igbo, ['title' => 'Anambra election date set', 'slug' => 'anambra', 'publish_at' => now()->subHours(3)]);
        $old = $this->published($editor, $igbo, ['title' => 'Old Igbo story', 'slug' => 'igbo-old', 'publish_at' => now()->subDays(3)]);
        app(ContentCache::class)->bump();

        $build = app(HomePage::class)->build();
        $this->assertTrue($build['lead']->is($home), 'a Nigeria or South-East story of the last day leads');

        $home->forceFill(['publish_at' => now()->subHours(HomePage::HOME_DESK_LEAD_HOURS + 1)])->save();
        $this->assertSame('world-new', app(HomePage::class)->build()['lead']->slug, 'older than a day: the newest story leads');

        Setting::put('home.lead_id', $old->id, $editor->id);
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($old), 'the editor\'s lead always wins');
    }

    public function test_editors_pin_stories_in_the_nigeria_row_from_the_front_page_screen(): void
    {
        $editor = $this->staff(Role::Editor);
        $igbo = $this->category('igbo');
        $world = $this->category('world');
        $stories = collect(range(1, 6))->map(fn ($i) => $this->published($editor, $igbo, ['title' => "Igbo story $i", 'slug' => "igbo-$i", 'publish_at' => now()->subDays(2)->subMinutes($i)]));
        $worldStory = $this->published($editor, $world, ['title' => 'A world story', 'slug' => 'world-pick', 'publish_at' => now()->subDays(3)]);

        $this->signIn($editor)->get(route('admin.frontpage'))->assertOk()
            ->assertSee('Nigeria row')->assertSee('How empty places are filled');
        $this->signIn($editor)->put(route('admin.frontpage.update'), [
            'lead_id' => '',
            // Positions 1 and 2: the sixth (oldest) Igbo story first, then a World story the editor wants there.
            'desk' => [$stories[5]->id => 1, $worldStory->id => 2, 999999 => 3],
        ])->assertRedirect();
        $this->assertSame([$stories[5]->id, $worldStory->id], HomePage::curation()['desk_ids'], 'unknown stories are dropped');

        $desk = app(HomePage::class)->build()['homeDesk'];
        $this->assertCount(HomePage::HOME_DESK_SIZE, $desk);
        $this->assertSame(['igbo-6', 'world-pick'], $desk->take(2)->pluck('slug')->all(), 'the picks first, in order');
    }

    public function test_the_lead_headline_gets_a_smaller_size_when_it_is_long(): void
    {
        $editor = $this->staff();
        $this->published($editor, null, ['title' => str_repeat('Long headline words ', 6), 'slug' => 'long-one']);
        $html = $this->get('/')->getContent();
        $this->assertMatchesRegularExpression('~<h2 class="lead-title lead-title-long">~', $html);
    }

    public function test_only_the_lead_picture_is_prioritised_and_card_pictures_are_responsive(): void
    {
        $editor = $this->staff(Role::Owner);
        config(['media.allow_unscanned' => true]);
        $media = app(\App\Services\Media\MediaPublisher::class)->approve(app(\App\Services\Media\MediaIngestor::class)->ingest(
            \Illuminate\Http\UploadedFile::fake()->image('photo.jpg', 1600, 1000), $editor, ['alt' => 'A photo', 'credit' => 'Test', 'license' => 'Test']
        )->fresh(), $editor);
        foreach (range(1, 9) as $i) {
            $this->published($editor, null, ['title' => "Story $i", 'slug' => "story-$i", 'lead_media_id' => $media->id, 'publish_at' => now()->subMinutes($i)]);
        }
        // Cards stand on the front page for pinned stories that have no place beside the lead.
        \App\Models\Setting::put('home.top_ids', \App\Models\Article::query()->whereIn('slug', array_map(fn (int $i) => "story-$i", range(2, 8)))->pluck('id')->all());
        $html = $this->get('/')->getContent();

        $this->assertSame(1, substr_count($html, 'fetchpriority="high"'), 'one prioritised image on the page');
        $top = $this->block($html, '<section class="news-block news-block-top"[^>]*>');
        $this->assertMatchesRegularExpression('~<div class="lb-media">.*?<img [^>]*loading="eager"[^>]*fetchpriority="high"~s', $top);
        // Cards: AVIF/WebP sources and a JPEG fallback in every width, the slot's sizes, lazy, empty alt (the headline says it).
        $cards = $this->block($html, '<section class="news-block" aria-labelledby="cards-title"[^>]*>');
        $this->assertSame(4, substr_count($cards, '<picture>'));
        $this->assertStringContainsString('type="image/webp"', $cards);
        $this->assertStringContainsString('sizes="'.e(\App\Support\ImageSizes::CARD).'"', $cards);
        preg_match_all('~<img\b[^>]*>~', $cards, $imgs);
        foreach ($imgs[0] as $img) {
            $this->assertStringContainsString('loading="lazy"', $img);
            $this->assertStringContainsString('alt=""', $img);
            $this->assertMatchesRegularExpression('~srcset="[^"]*480w[^"]*800w~', $img);
            $this->assertMatchesRegularExpression('~width="\d+" height="\d+"~', $img);
        }
        // A card is at most about 360 px wide: no file wider than 800 px is offered, even to a 3x phone screen.
        $this->assertStringNotContainsString('1200w', $cards);
        $this->assertStringNotContainsString('1600w', $cards);
        $this->assertStringContainsString('1200w', $top, 'the lead picture keeps its wide files');
    }

    public function test_the_nigeria_row_asks_for_thumbnail_sized_files_on_phones(): void
    {
        $editor = $this->staff(Role::Owner);
        config(['media.allow_unscanned' => true]);
        $media = app(\App\Services\Media\MediaPublisher::class)->approve(app(\App\Services\Media\MediaIngestor::class)->ingest(
            \Illuminate\Http\UploadedFile::fake()->image('photo.jpg', 1600, 1000), $editor, ['alt' => 'A photo', 'credit' => 'Test', 'license' => 'Test']
        )->fresh(), $editor);
        $igbo = $this->category('igbo');
        foreach (range(1, 6) as $i) {
            $this->published($editor, $igbo, ['title' => "Igbo $i", 'slug' => "igbo-thumb-$i", 'lead_media_id' => $media->id, 'publish_at' => now()->subHours(30 + $i)]);
        }
        $html = $this->get('/')->getContent();
        $desk = $this->block($html, '<section class="news-block home-desk"[^>]*>');
        $this->assertStringContainsString('sizes="'.e(\App\Support\ImageSizes::DESK).'"', $desk);
        $this->assertStringNotContainsString('1200w', $desk);
    }
}
