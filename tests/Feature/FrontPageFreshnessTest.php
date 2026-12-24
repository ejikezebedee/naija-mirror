<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Setting;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\HomePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Front-page choices expire (HomePage rule 5; owner's complaint of 2026-12-15: a three-day-old story kept the lead while
 * the newsroom published about 18 new ones a morning). The chosen lead, a featured story and the pinned stories hold
 * for HOME_LEAD_MAX_HOURS after the later of publication and the choice, then the automatic rules fill the place.
 */
class FrontPageFreshnessTest extends TestCase
{
    use RefreshDatabase;

    /** A published story, created $hoursAgo hours ago (a featured one chosen as the lead then). */
    private function storyFrom(int $hoursAgo, array $attributes, ?string $category = 'technology'): Article
    {
        $this->travelTo(now()->subHours($hoursAgo));
        $chosen = ! empty($attributes['featured']) ? ['featured_at' => now()] : [];
        $story = $this->published($this->staff(Role::Editor), $category ? $this->category($category) : null, $attributes + $chosen + ['publish_at' => now()]);
        $this->travelBack();

        return $story;
    }

    /** @return list<int> every story id placed in the page's blocks (Most read may repeat one by design; it is empty here) */
    private function placedIds(array $build): array
    {
        $ids = array_merge(
            $build['live']->pluck('id')->all(),
            $build['lead'] ? [$build['lead']->id] : [],
            $build['homeDesk']->pluck('id')->all(),
            $build['briefing']->pluck('id')->all(),
            $build['latest']->pluck('id')->all(),
            $build['more']->pluck('id')->all(),
        );
        foreach ($build['sections'] as $block) {
            $ids = array_merge($ids, $block['articles']->pluck('id')->all());
        }

        return $ids;
    }

    public function test_the_limit_defaults_to_24_hours_and_is_configurable(): void
    {
        $this->assertSame(24, HomePage::choiceHours());
        config(['site.home_lead_max_hours' => 6]);
        $this->assertSame(6, HomePage::choiceHours());
        config(['site.home_lead_max_hours' => 0]);
        $this->assertSame(1, HomePage::choiceHours(), 'never less than an hour');
    }

    public function test_a_stale_featured_story_no_longer_leads_and_the_newest_qualifying_story_does(): void
    {
        $stale = $this->storyFrom(72, ['title' => 'Immigration cyberattack confirmed', 'slug' => 'nis-cyberattack', 'featured' => true]);
        $this->storyFrom(5, ['title' => 'Newest world story', 'slug' => 'world-new'], 'world');
        $home = $this->storyFrom(9, ['title' => 'Anambra election date set', 'slug' => 'anambra'], 'igbo');

        $build = app(HomePage::class)->build();
        $this->assertTrue($build['lead']->is($home), 'the newest Nigeria or South-East story of the last day leads');
        $this->assertTrue($stale->fresh()->featured, 'the editor\'s flag is kept, only no longer honoured');
        $this->assertContains($stale->id, $this->placedIds($build), 'the stale story is still on the page, lower down');

        // No home story of the last day: the newest story leads.
        $home->forceFill(['publish_at' => now()->subHours(30), 'updated_at' => now()->subHours(30)])->save();
        $this->assertSame('world-new', app(HomePage::class)->build()['lead']->slug);
    }

    public function test_a_fresh_featured_story_still_leads(): void
    {
        $this->storyFrom(1, ['title' => 'Newest world story', 'slug' => 'world-new'], 'world');
        $featured = $this->storyFrom(20, ['title' => 'Featured story', 'slug' => 'featured', 'featured' => true]);

        $this->assertTrue(app(HomePage::class)->build()['lead']->is($featured), 'featured and saved 20 hours ago: still leads');

        $this->travel(5)->hours();
        $this->assertSame('world-new', app(HomePage::class)->build()['lead']->slug, '25 hours after: automatic');
    }

    public function test_saving_a_featured_story_again_renews_it(): void
    {
        $editor = $this->staff(Role::Editor);
        $featured = $this->storyFrom(72, ['title' => 'An older story', 'slug' => 'older', 'featured' => true]);
        $this->storyFrom(1, ['title' => 'Newest story', 'slug' => 'newest'], 'world');
        // The page names the minute: a real clock could pass into the next one between saving and looking. Only now, because
        // storyFrom() sets the clock going again.
        $this->freezeSecond();
        $this->assertSame('newest', app(HomePage::class)->build()['lead']->slug);

        $this->signIn($editor)->get('/admin/articles/'.$featured->id.'/edit')->assertOk()
            ->assertSee('Lead expired')->assertSee('Save the story to make it lead again for 24 hours');

        $f = $featured->fresh();
        $this->signIn($editor)->put('/admin/articles/'.$f->id, [
            'category_id' => $f->category_id, 'title' => $f->title, 'excerpt' => $f->excerpt, 'body' => $f->body,
            'body_format' => $f->body_format, 'kind' => $f->kind->value, 'status' => $f->status->value,
            'seo_title' => $f->seo_title, 'seo_description' => $f->seo_description, 'indexable' => 1, 'featured' => 1,
            'version' => $f->revision,
        ])->assertSessionHasNoErrors();

        $this->assertTrue(app(HomePage::class)->build()['lead']->is($featured), 'saved again: leads for another day');
        $this->signIn($editor)->get('/admin/articles/'.$featured->id.'/edit')->assertOk()
            ->assertSee('Lead until '.HomePage::displayTime(now()->addHours(24)).', then automatic');
    }

    public function test_re_saves_that_carry_the_current_value_do_not_renew_a_featured_story(): void
    {
        $editor = $this->staff(Role::Editor);
        $featured = $this->storyFrom(72, ['title' => 'An older story', 'slug' => 'older', 'featured' => true]);
        $this->storyFrom(1, ['title' => 'Newest story', 'slug' => 'newest'], 'world');
        $workflow = app(ArticleWorkflow::class);

        // A correction's date stamp (as the newsroom API and the corrections screen write it) and a re-save with the
        // current values (as bulk actions and the automated newsroom's publisher do) both move updated_at ...
        Article::query()->whereKey($featured->id)->update(['content_updated_at' => now()]);
        $f = $featured->fresh();
        $workflow->update($editor, $f, $workflow->currentInput($f), $f->revision, 'bulk_publish');
        $this->assertTrue($featured->fresh()->updated_at->greaterThan(now()->subMinute()));

        // ... but not the lead's clock.
        $this->assertTrue($featured->fresh()->featured_at->lessThan(now()->subHours(70)));
        $this->assertSame('newest', app(HomePage::class)->build()['lead']->slug);

        // Turning the flag off and on again is a person's new choice: it starts the 24 hours again.
        $f = $featured->fresh();
        $f = $workflow->update($editor, $f, ['featured' => false] + $workflow->currentInput($f), $f->revision);
        $workflow->update($editor, $f, ['featured' => true] + $workflow->currentInput($f), $f->revision);
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($featured));
    }

    public function test_the_chosen_lead_expires_and_saving_the_front_page_again_renews_it(): void
    {
        $editor = $this->staff(Role::Editor);
        $chosen = $this->storyFrom(72, ['title' => 'Editor\'s lead', 'slug' => 'chosen']);
        $this->storyFrom(1, ['title' => 'Newest story', 'slug' => 'newest'], 'world');

        $this->travelTo(now()->subHours(30));
        $this->signIn($editor)->put(route('admin.frontpage.update'), ['lead_id' => $chosen->id])->assertRedirect();
        $this->travelBack();

        $this->assertSame('newest', app(HomePage::class)->build()['lead']->slug, 'chosen 30 hours ago: automatic now');
        $this->assertSame($chosen->id, HomePage::curation()['lead_id'], 'the choice is kept, only no longer honoured');
        $this->signIn($editor)->get(route('admin.frontpage'))->assertOk()
            ->assertSee('Lead choice expired')->assertSee('the lead is automatic now');

        // The same choice saved again (the value does not change) renews it.
        $this->signIn($editor)->put(route('admin.frontpage.update'), ['lead_id' => $chosen->id])->assertRedirect();
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($chosen));
        $this->signIn($editor)->get(route('admin.frontpage'))->assertOk()
            ->assertSee('Lead until '.HomePage::displayTime(now()->addHours(24)).', then automatic');
    }

    public function test_pinned_top_stories_and_nigeria_picks_expire_too(): void
    {
        $editor = $this->staff(Role::Editor);
        $pinned = $this->storyFrom(72, ['title' => 'Pinned top story', 'slug' => 'pinned']);
        $deskPick = $this->storyFrom(72, ['title' => 'Pinned world story', 'slug' => 'desk-pick'], 'world');
        foreach (range(1, 6) as $i) {
            $this->storyFrom($i, ['title' => "Igbo story $i", 'slug' => "igbo-$i"], 'igbo');
            $this->storyFrom($i, ['title' => "Business story $i", 'slug' => "business-$i"], 'business');
        }

        $this->signIn($editor)->put(route('admin.frontpage.update'), ['lead_id' => '', 'top' => [$pinned->id => 1], 'desk' => [$deskPick->id => 1]])->assertRedirect();
        $build = app(HomePage::class)->build();
        $this->assertTrue($build['briefing']->first()->is($pinned), 'freshly pinned: first top story');
        $this->assertTrue($build['homeDesk']->first()->is($deskPick), 'freshly picked: first in the Nigeria row');

        $this->travel(25)->hours();
        $build = app(HomePage::class)->build();
        $this->assertFalse($build['briefing']->first()->is($pinned), 'a day later: the top stories are automatic');
        $this->assertNotContains($deskPick->id, $build['homeDesk']->pluck('id')->all(), 'a day later: the Nigeria row is automatic');
        $this->assertSame([$pinned->id], HomePage::curation()['top_ids'], 'the pins are kept');
        $this->signIn($editor)->get(route('admin.frontpage'))->assertOk()->assertSee('those places are automatic now');
    }

    public function test_no_story_appears_twice_with_fresh_and_stale_choices(): void
    {
        $editor = $this->staff(Role::Editor);
        $stories = collect();
        foreach (['technology', 'world', 'igbo', 'business', 'politics', 'africa'] as $n => $section) {
            foreach (range(1, 6) as $i) {
                $stories->push($this->storyFrom($n * 6 + $i, ['title' => "$section story $i", 'slug' => "$section-$i", 'featured' => $i === 1], $section));
            }
        }
        // Stale choices (made two days ago) and fresh featured flags: every kind of place is filled once.
        $this->travelTo(now()->subHours(48));
        $this->signIn($editor)->put(route('admin.frontpage.update'), [
            'lead_id' => $stories[0]->id, 'top' => [$stories[7]->id => 1, $stories[13]->id => 2], 'desk' => [$stories[19]->id => 1],
        ])->assertRedirect();
        $this->travelBack();

        $ids = $this->placedIds(app(HomePage::class)->build());
        $this->assertSame(count($ids), count(array_unique($ids)), 'no story twice (stale choices)');

        $this->signIn($editor)->put(route('admin.frontpage.update'), [
            'lead_id' => $stories[0]->id, 'top' => [$stories[7]->id => 1, $stories[13]->id => 2], 'desk' => [$stories[19]->id => 1],
        ])->assertRedirect();
        $build = app(HomePage::class)->build();
        $this->assertTrue($build['lead']->is($stories[0]));
        $ids = $this->placedIds($build);
        $this->assertSame(count($ids), count(array_unique($ids)), 'no story twice (fresh choices)');
    }
}
