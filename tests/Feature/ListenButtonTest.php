<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Listen to this story": the reader's own device reads it aloud; the text goes to nobody. The office can switch it off. */
class ListenButtonTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_story_offers_it_hidden_until_the_device_can_speak(): void
    {
        $story = $this->published($this->staff(), $this->category('politics'));
        $this->get($story->url())->assertOk()->assertSee('data-listen hidden', false)->assertSee('assets/listen.js', false);
        $this->get('/politics')->assertOk()->assertDontSee('assets/listen.js', false);
    }

    public function test_what_a_reader_must_know_is_read_aloud_too(): void
    {
        $editor = $this->staff();
        $story = $this->published($editor, $this->category('politics'), ['kind' => 'sponsored', 'sponsor' => 'Acme Ltd', 'affiliate_links' => true]);
        $story->corrections()->create(['user_id' => $editor->id, 'type' => 'retraction', 'note' => 'The documents were forged.', 'published_at' => now()]);
        $html = $this->get($story->url())->assertOk()->getContent();
        preg_match_all('~<[^>]*data-listen-part[^>]*>\s*(?:<strong>)?([^<]{0,40})~', $html, $parts);
        $this->assertCount(6, $parts[1], implode(' | ', $parts[1]));
        $this->assertStringStartsWith('Retracted', $parts[1][0]);
        $this->assertStringContainsString($story->title, $parts[1][1]);
        $this->assertStringContainsString('Sponsored', $parts[1][4]);
        $this->assertStringContainsString('affiliate links', $parts[1][5]);

        // Plain news does not begin with its type note.
        $news = $this->published($editor, $this->category('politics'));
        $this->assertSame(2, substr_count($this->get($news->url())->getContent(), 'data-listen-part'));
    }

    public function test_a_live_page_is_not_offered_because_its_updates_would_be_left_out(): void
    {
        $live = $this->published($this->staff(), $this->category('politics'), ['kind' => 'live']);
        $this->get($live->url())->assertOk()->assertDontSee('data-listen hidden', false);
    }

    public function test_only_voices_on_the_device_are_used(): void
    {
        $js = (string) file_get_contents(public_path('assets/listen.js'));
        $this->assertStringContainsString('localService', $js);
        foreach (['fetch(', 'XMLHttpRequest', 'http://', 'https://', 'sendBeacon'] as $network) {
            $this->assertStringNotContainsString($network, $js);
        }
    }

    public function test_the_office_can_switch_it_off_and_on(): void
    {
        $owner = $this->staff();
        $story = $this->published($owner, $this->category('politics'));
        Setting::put('features.listen', false, $owner->id);
        $this->get($story->url())->assertOk()->assertDontSee('data-listen hidden', false)->assertDontSee('assets/listen.js', false);
        Setting::put('features.listen', true, $owner->id);
        app(\App\Services\ContentCache::class)->bump();
        $this->get($story->url())->assertOk()->assertSee('data-listen hidden', false);
    }

    public function test_the_settings_page_has_the_switch(): void
    {
        $this->signIn($this->staff('owner'))->get('/admin/settings')->assertOk()->assertSee('name="features__listen"', false);
    }
}
