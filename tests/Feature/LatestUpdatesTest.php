<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class LatestUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_latest_list_and_change_check_obey_visibility_and_edits(): void
    {
        $user = $this->staff();
        $item = $this->published($user, $this->category('business'), ['title' => 'Fresh report']);
        $this->published($user, null, ['title' => 'Other desk', 'indexable' => false]);
        $this->get('/latest')->assertOk()->assertSee('Other desk')->assertSee('Fresh report')->assertSee('WAT');
        $hash = $this->get('/latest?check=1')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $hash);
        $this->article($user, null, ['title' => 'Not ready']);
        $this->published($user, null, ['title' => 'Not ready', 'embargo_until' => now()->addDay()]);
        $this->published($user, null, ['title' => 'Not ready', 'publish_at' => now()->addDay()]);
        $this->published($user, null, ['title' => 'Not ready', 'kind' => 'sponsored']);
        $this->get('/latest')->assertOk()->assertDontSee('Not ready');
        $this->get('/latest?check=1')->assertContent($hash);
        $this->get('/latest?desk=business')->assertOk()->assertSee('Fresh report')->assertDontSee('Other desk')->assertSee('Showing 1 of');
        $this->get('/latest?desk[]=x')->assertStatus(400);
        $item->update(['title' => 'Correction <script>']);
        $this->assertNotSame($hash, $this->get('/latest?check=1')->getContent());
        $this->get('/latest')->assertSee('Correction <script>')->assertDontSee('Correction <script>', false);
    }

    public function test_artwork_report_excludes_private_and_old_items_from_news_window(): void
    {
        $user = $this->staff();
        $item = $this->published($user, null, ['title' => 'Current story']);
        $this->published($user, null, ['title' => 'Archive report', 'first_published_at' => now()->subWeek()]);
        $this->published($user, null, ['title' => 'Search excluded', 'indexable' => false]);
        $this->article($user);
        Artisan::call('seo:artwork-queue', ['--news-only' => true]);
        $one = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($item->id, $one['id']);
        $this->assertTrue($one['news_window']);
        $this->assertSame('needs_story_image', $one['reason']);
        Artisan::call('seo:artwork-queue');
        $this->assertCount(2, explode("\n", trim(Artisan::output())));
        $this->assertNull($item->fresh()->lead_media_id);
    }
}
