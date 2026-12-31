<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\EditorialQuality;
use App\Services\Newsroom\GateResult;
use App\Services\Newsroom\NewsroomDesk;
use App\Services\Newsroom\NewsroomMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class EditorialQualityTest extends TestCase
{
    use NewsroomApiHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
    }

    public function test_saving_another_setting_preserves_the_server_limit_without_expanding_editor_permissions(): void
    {
        $owner = $this->staff(Role::Owner);
        $desk = app(NewsroomDesk::class);
        $desk->put('daily_limit', 100000, $owner->id);
        $this->signIn($owner)->get(route('admin.newsroom-desk.index'))->assertOk()
            ->assertSee('Leave blank to keep 100,000 per engine')
            ->assertDontSee('max="200" required value="100000"', false);
        $url = route('admin.newsroom-desk.settings');
        $settings = ['enabled' => '1', 'gap_seconds' => '19'];
        $this->put($url, $settings + ['daily_limit' => ''])->assertSessionHasNoErrors();
        $this->assertSame(100000, $desk->dailyLimit());
        $this->assertSame(19, $desk->gapSeconds());
        $this->assertTrue($desk->enabled());
        $this->put($url, $settings + ['daily_limit' => 201])->assertSessionHasErrors('daily_limit');
        $this->assertSame(100000, $desk->dailyLimit());
        $this->put($url, $settings + ['daily_limit' => 200])->assertSessionHasNoErrors();
        $this->assertSame(200, $desk->dailyLimit());
        $this->put($url, $settings + ['daily_limit' => ''])->assertSessionHasErrors('daily_limit');
        $this->put($url, $settings + ['daily_limit' => 100000])->assertSessionHasErrors('daily_limit');
        $this->assertSame(200, $desk->dailyLimit());
    }

    public function test_a_warning_allows_independent_verification_and_publication_and_saves_the_score(): void
    {
        $this->fakeWeb();
        $check = $this->api('POST', '/packages/check', $this->validPackage(), $this->researchSecret)
            ->assertOk()->assertJsonPath('ok', true);
        $this->assertContains('source_support', array_column($check->json('quality.findings'), 'code'));
        $id = $this->verifiedPackage();
        $this->api('POST', "/packages/$id/publish", [], $this->publishSecret)->assertOk();
        $package = NewsroomPackage::findOrFail($id);
        $this->assertSame('published', $package->status);
        $score = $package->gate_report['publication']['quality']['score'];
        $this->assertSame($check->json('quality.score'), $score);
        $this->assertLessThan(100, $score);
        $this->assertTrue($package->gate_report['publication']['gates']['G6']['pass']);
        $this->assertSame(1, app(NewsroomDesk::class)->publicationWindow()['hour']);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.newsroom-desk.index'))
            ->assertOk()->assertSee('newsroom-monitor.js')->assertSee($score.'/100');
        $this->get(route('admin.newsroom-desk.index', ['monitor' => 1]))
            ->assertOk()->assertSee('data-newsroom-snapshot')->assertSee($score.'/100')->assertSee('Unavailable');
    }

    public function test_recycling_the_same_body_with_different_urls_and_headline_is_detected_before_publication(): void
    {
        $this->fakeWeb();
        $id = $this->verifiedPackage();
        $this->api('POST', "/packages/$id/publish", [], $this->publishSecret)->assertOk();
        $clone = $this->validPackage(['headline' => 'Borrowing costs climb after economic policy meeting in Abuja',
            'sources' => $this->otherSources()]);
        $check = $this->api('POST', '/packages/check', $clone, $this->researchSecret)
            ->assertOk()->assertJsonPath('gates.duplicate.pass', true)->assertJsonPath('gates.quality.pass', false);
        $this->assertContains('story_duplicate', array_column($check->json('quality.findings'), 'code'));
        $this->api('POST', '/packages', $clone, $this->researchSecret)->assertStatus(422);
        $this->assertSame(0, app(NewsroomDesk::class)->refusals('submit'));
        $this->assertSame(1, app(NewsroomDesk::class)->publishedToday());
    }

    public function test_only_the_bad_story_fails_and_no_other_gate_is_weakened(): void
    {
        $one = EditorialQuality::assess(['body' => 'Nine of eight seats changed hands.'], ['G1' => new GateResult(true)]);
        $this->assertFalse($one['passed']);
        $this->assertFalse($one['gates']['quality']['pass']);
        $this->assertTrue(EditorialGates::nobodysFault($one, false));
        $this->assertTrue(EditorialGates::nobodysFault($one, true));
        $both = EditorialQuality::assess(['body' => 'Nine of eight seats changed hands.'], ['G1' => new GateResult(false, ['failed'])]);
        $this->assertFalse($both['passed']);
        $this->assertFalse(EditorialGates::nobodysFault($both, false));
        $this->assertFalse(EditorialGates::nobodysFault($both, true));
        $this->assertNull(app(NewsroomDesk::class)->pausedReason());
    }

    public function test_monitor_requires_the_same_admin_permission_and_handles_an_engine_outage(): void
    {
        $url = route('admin.newsroom-desk.index', ['monitor' => 1]);
        $this->signIn($this->staff(Role::Editor))->get($url)->assertForbidden();
        $this->travelTo(now()->startOfMinute());
        config(['news_engine.url' => 'http://news.test', 'news_engine.key' => 'test-only',
            'news_engine.football.token_prefix' => 'football-', 'news_engine.football.url' => 'http://ball.test',
            'news_engine.football.key' => 'test-only']);
        Http::fake(['news.test/*' => Http::response(['last_turn' => now()->timestamp - 19, 'settings' => ['collect' => true],
            'problems' => [], 'sources' => [], 'ai' => [], 'desks' => [], 'waiting' => [], 'chosen' => [], 'next' => [], 'wait' => []]),
            'ball.test/*' => Http::response([], 503)]);
        $this->signIn($this->staff(Role::Owner))->get($url)->assertOk()
            ->assertSee('Next scheduled run')->assertSee(now()->addSeconds(41)->toDateTimeString())
            ->assertSee('Football engine')->assertSee('Unavailable')->assertDontSee('test-only');
        Http::assertSentCount(2);
    }

    public function test_volume_windows_exclude_updates_and_other_engines_and_throttle_alerts_without_pausing(): void
    {
        config(['news_engine.football.token_prefix' => 'football-']);
        [$token] = NewsroomToken::issue('football-test', ['stories:submit'], 1);
        $desk = app(NewsroomDesk::class);
        $engine = new NewsEngine(NewsEngine::FOOTBALL);
        $ball = $desk->for($engine);
        foreach ([1, 2, 3, 4, 12, 61] as $minutes) {
            NewsroomPackage::create(['newsroom_token_id' => $token->id, 'status' => 'published',
                'published_at' => now()->subMinutes($minutes), 'content_hash' => hash('sha256', (string) $minutes),
                'payload' => ['headline' => '<script>alert(1)</script>']]);
        }
        $this->fakeWeb();
        $id = $this->verifiedPackage();
        $this->api('POST', "/packages/$id/publish", [], $this->publishSecret)->assertOk();
        $original = NewsroomPackage::findOrFail($id);
        NewsroomPackage::create(['newsroom_token_id' => $this->researchToken->id, 'status' => 'published',
            'published_at' => now(), 'content_hash' => hash('sha256', 'change'), 'changes_article_id' => $original->article_id,
            'payload' => ['headline' => 'An update']]);
        $this->assertSame(1, $desk->publicationWindow()['hour']);
        $this->assertSame(5, $ball->publicationWindow()['hour']);
        $this->assertSame(4, $ball->publicationWindow()['burst']);
        $this->assertNull(NewsroomMonitor::alert('news', ['hour' => 29, 'burst' => 11]));
        $this->assertNotNull(NewsroomMonitor::alert('news', ['hour' => 30, 'burst' => 2]));
        $this->assertNotNull(NewsroomMonitor::alert('football', ['hour' => 8, 'burst' => 1]));
        $this->signIn($this->staff(Role::Owner))->get(route('admin.newsroom-desk.index', ['monitor' => 1]))
            ->assertOk()->assertSee('High publishing volume')->assertDontSee('<script>alert(1)</script>', false);
        Log::spy();
        NewsroomMonitor::afterPublication($ball, $engine);
        NewsroomMonitor::afterPublication($ball, $engine);
        Log::shouldHaveReceived('warning')->once();
        $this->assertTrue(Cache::has('newsroom:burst:football'));
        $this->assertNull($ball->pausedReason());
        $this->assertNull($desk->pausedReason());
    }
}
