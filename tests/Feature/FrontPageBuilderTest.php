<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\BreakingAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Homepage builder (editors choose lead, top stories, section order) and breaking news. */
class FrontPageBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_chooses_the_lead_and_top_stories_in_order(): void
    {
        $editor = $this->staff(Role::Editor);
        $politics = $this->category('politics');
        $a = $this->published($editor, $politics, ['title' => 'Older lead story', 'slug' => 'older', 'publish_at' => now()->subDays(3)]);
        $b = $this->published($editor, $politics, ['title' => 'Second pick', 'slug' => 'second', 'publish_at' => now()->subDays(2)]);
        $c = $this->published($editor, $politics, ['title' => 'First pick', 'slug' => 'first', 'publish_at' => now()->subDay()]);
        $this->published($editor, $politics, ['title' => 'Newest story', 'slug' => 'newest', 'publish_at' => now()->subMinutes(5)]);

        $this->signIn($editor)->put('/admin/front-page', ['lead_id' => $a->id, 'top' => [$c->id => 1, $b->id => 2]])->assertSessionHasNoErrors();

        $html = $this->get('/')->assertOk()->getContent();
        $lead = strpos($html, 'class="lead-title"');
        $this->assertNotFalse($lead);
        $this->assertStringContainsString('Older lead story', substr($html, $lead, 400));
        $briefing = substr($html, strpos($html, 'id="briefing-title"'));
        $this->assertLessThan(strpos($briefing, 'Second pick'), strpos($briefing, 'First pick'));
        $this->assertLessThan(strpos($briefing, 'Newest story'), strpos($briefing, 'Second pick'), 'chosen stories come before the automatic ones');
        $this->assertTrue(AuditLog::query()->where('event', 'homepage.updated')->exists());
        $this->signIn($editor)->get('/admin/front-page')->assertOk()->assertSee('Older lead story')->assertSee('What readers see now');
    }

    public function test_an_unpublished_lead_is_refused_and_a_lead_that_goes_away_falls_back(): void
    {
        $editor = $this->staff(Role::Editor);
        $draft = $this->article($editor, null, ['title' => 'Secret draft']);
        $this->signIn($editor)->put('/admin/front-page', ['lead_id' => $draft->id])->assertSessionHasErrors('lead_id');

        $story = $this->published($editor, null, ['title' => 'Chosen lead', 'slug' => 'chosen']);
        $this->published($editor, null, ['title' => 'Other story', 'slug' => 'other']);
        $this->signIn($editor)->put('/admin/front-page', ['lead_id' => $story->id])->assertSessionHasNoErrors();
        $story->update(['status' => 'archived']);
        app(\App\Services\ContentCache::class)->bump();

        $this->get('/')->assertOk()->assertDontSee('Chosen lead')->assertSee('Other story');
    }

    public function test_sections_can_be_reordered_and_hidden(): void
    {
        $editor = $this->staff(Role::Editor);
        $politics = $this->category('politics');
        $business = $this->category('business');
        $this->published($editor, $politics, ['title' => 'Politics one', 'slug' => 'p1']);
        $this->published($editor, $business, ['title' => 'Business one', 'slug' => 'b1']);

        $this->signIn($editor)->put('/admin/front-page', ['sections_present' => 1, 'section_order' => ['business' => 1, 'politics' => 2], 'show' => ['business']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['business'], \App\Services\HomePage::configuredSections());
        $hidden = \App\Services\HomePage::curation()['hidden_sections'];
        $this->assertContains('politics', $hidden);
        $this->assertNotContains('business', $hidden);
    }

    public function test_only_editors_use_the_builder(): void
    {
        $this->signIn($this->staff(Role::Author))->get('/admin/front-page')->assertForbidden();
        $sectionEditor = $this->staff(Role::SectionEditor);
        $this->signIn($sectionEditor)->put('/admin/front-page', ['lead_id' => null])->assertForbidden();
    }

    public function test_breaking_news_shows_on_every_page_until_ended(): void
    {
        $editor = $this->staff(Role::EditorInChief);
        $story = $this->published($editor, null, ['title' => 'Full story', 'slug' => 'full-story']);

        $this->signIn($editor)->post('/admin/breaking', ['headline' => 'INEC announces new election date', 'level' => 'breaking', 'article_id' => $story->id, 'hours' => 3])
            ->assertSessionHasNoErrors();
        $alert = BreakingAlert::query()->firstOrFail();
        $this->assertTrue($alert->expires_at->between(now()->addHours(3)->subMinute(), now()->addHours(3)->addMinute()));

        $this->get('/')->assertOk()->assertSee('INEC announces new election date')->assertSee(route('article', 'full-story'), false);
        $this->get('/podcast')->assertOk()->assertSee('INEC announces new election date');

        $this->signIn($editor)->post("/admin/breaking/{$alert->id}/end")->assertRedirect();
        $this->assertNotNull($alert->fresh()->ended_at);
        $this->get('/')->assertOk()->assertDontSee('INEC announces new election date');
        $this->assertTrue(AuditLog::query()->where('event', 'breaking.ended')->exists());
    }

    public function test_an_alert_disappears_when_it_expires_even_if_the_bar_is_cached(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post('/admin/breaking', ['headline' => 'Short-lived alert', 'level' => 'alert', 'hours' => 1])->assertSessionHasNoErrors();
        $this->get('/')->assertSee('Short-lived alert');

        $this->travel(61)->minutes();
        $this->get('/')->assertOk()->assertDontSee('Short-lived alert');
        // Even a list cached before expiry is filtered at render time.
        $cached = [['headline' => 'Cached alert', 'level' => 'alert', 'label' => 'Alert', 'url' => null, 'expires' => now()->subSecond()->getTimestamp()]];
        $this->assertSame([], \App\Models\BreakingAlert::stillShowing($cached));
    }

    public function test_expired_alerts_are_not_shown_and_draft_links_are_refused(): void
    {
        $editor = $this->staff(Role::Editor);
        BreakingAlert::create(['headline' => 'Old alert', 'level' => 'alert', 'starts_at' => now()->subHours(5), 'expires_at' => now()->subHour(), 'created_by' => $editor->id]);
        $this->get('/')->assertOk()->assertDontSee('Old alert');

        $draft = $this->article($editor, null, ['title' => 'Unpublished']);
        $this->signIn($editor)->post('/admin/breaking', ['headline' => 'Something', 'level' => 'breaking', 'article_id' => $draft->id, 'hours' => 1])->assertSessionHasErrors('article_id');
        $this->signIn($editor)->post('/admin/breaking', ['headline' => '', 'level' => 'breaking', 'hours' => 1])->assertSessionHasErrors('headline');
        $this->signIn($this->staff(Role::Author))->post('/admin/breaking', ['headline' => 'X', 'level' => 'breaking', 'hours' => 1])->assertForbidden();
    }
}
