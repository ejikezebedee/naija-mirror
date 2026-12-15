<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Services\HomePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * HomePage rule 5: a featured story's 24 hours count from featured_at (a person's choice), so the automated newsroom's
 * own writes on a published story (a correction, a restore) move updated_at but never bring a stale lead back.
 */
class FeaturedLeadAutomaticWritesTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    public function test_an_ai_correction_and_restore_do_not_renew_a_stale_featured_lead(): void
    {
        $id = $this->verifiedPackage();
        $story = Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
        $firstRevision = $story->revisions()->orderBy('id')->firstOrFail();
        // An editor chose it as the lead three days ago, when it was published.
        Article::query()->whereKey($story->id)->update(['featured' => true, 'featured_at' => now()->subHours(72), 'publish_at' => now()->subHours(72), 'updated_at' => now()->subHours(72)]);
        $newer = $this->published($this->staff(), $this->category('world'), ['title' => 'A newer story', 'slug' => 'newer-story', 'publish_at' => now()->subHour()]);
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($newer), 'stale before the automatic writes');

        $this->api('POST', '/stories/'.$story->id.'/restore', ['revision_id' => $firstRevision->id], $this->publishSecret)->assertOk();
        $this->api('POST', '/stories/'.$story->id.'/corrections', ['type' => 'correction', 'note' => 'An earlier version gave the wrong meeting day.'], $this->publishSecret)->assertCreated();

        $fresh = $story->fresh();
        $this->assertTrue($fresh->updated_at->greaterThan(now()->subMinute()), 'the automatic writes did move updated_at');
        $this->assertTrue($fresh->featured);
        $this->assertTrue($fresh->featured_at->lessThan(now()->subHours(70)), 'but not featured_at');
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($newer), 'still not the lead');
    }
}
