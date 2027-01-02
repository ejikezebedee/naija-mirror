<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\AuditLog;
use App\Models\BreakingAlert;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\Setting;
use App\Notifications\NewsroomNotice;
use App\Services\BreakingPriority;
use App\Services\HomePage;
use App\Services\Newsroom\NewsroomAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BreakingPriorityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(NewsroomAccount::class)->ensure();
        config(['site.auto_breaking_news' => true, 'news_engine.url' => '', 'news_engine.key' => '']);
    }

    private function report(array $attributes = [], string $section = 'world'): Article
    {
        return $this->published($this->staff(), $this->category($section), $attributes + [
            'title' => 'US and Israel launch new strikes on Iran, officials say',
            'excerpt' => 'Officials confirmed new military strikes. Blasts were reported across the region.',
            'publish_at' => now()->subHours(8),
        ]);
    }

    /** @param list<string> $domains */
    private function sources(Article $article, array $domains, bool $verified = true): array
    {
        $urls = [];
        foreach ($domains as $i => $domain) {
            $url = 'https://'.$domain.'/report/'.$i;
            ArticleSource::query()->create([
                'article_id' => $article->id, 'title' => 'Corroborating report', 'url' => $url,
                'publisher' => $domain, 'source_type' => 'media', 'position' => $i + 1,
                'verified_by' => $verified ? $article->user_id : null,
                'verified_at' => $verified ? now() : null,
            ]);
            $urls[] = ['url' => $url];
        }

        return $urls;
    }

    private function publishProof(Article $article, array $sources, bool $passed = true): void
    {
        [$writer] = NewsroomToken::issue('writer-fixture', ['packages:submit'], null);
        [$checker] = NewsroomToken::issue('checker-fixture', ['packages:verify'], null);
        $payload = ['headline' => $article->title, 'sources' => $sources];
        NewsroomPackage::query()->create([
            'article_id' => $article->id, 'newsroom_token_id' => $writer->id,
            'verified_by_token_id' => $checker->id, 'status' => NewsroomPackage::PUBLISHED,
            'content_hash' => NewsroomPackage::hashPayload($payload), 'payload' => $payload,
            'gate_report' => ['publication' => ['passed' => $passed]], 'published_at' => now(),
        ]);
    }

    public function test_confirmed_iran_story_outranks_newer_featured_sports_without_republishing(): void
    {
        $article = $this->report();
        // These are actual registered outlets used by the report in the 2 Jan edition.
        $this->publishProof($article, $this->sources($article, ['eldeber.com.bo', 'elespectador.com', 'eldiario.es', 'elcomercio.pe'], false));
        $sports = $this->published($this->staff(), $this->category('sports'), ['title' => 'Football team update', 'featured' => true, 'featured_at' => now()]);
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($sports));

        $this->artisan('newsroom:breaking-priority')->assertSuccessful();
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($article));
        $this->assertSame($article->url(), BreakingAlert::forBar()[0]['url']);
        $this->get('/')->assertOk()->assertSee('Breaking news')->assertSee($article->title);
        $this->assertSame(2, Article::query()->count(), 'no second article or duplicate publication');
        $this->assertSame(1, BreakingAlert::query()->count());
        $this->assertTrue(AuditLog::query()->where('event', 'breaking.automatic')->exists());

        $this->artisan('newsroom:breaking-priority')->assertSuccessful();
        $this->assertSame(1, BreakingAlert::query()->count());
    }

    public function test_editor_can_choose_a_different_lead_and_end_an_automatic_alert(): void
    {
        $article = $this->report();
        $this->sources($article, ['reuters.com', 'apnews.com', 'bbc.com']);
        $editor = $this->staff();
        $home = $this->published($editor, $this->category('nigeria'), ['title' => 'Editor choice']);
        $this->assertSame(1, app(BreakingPriority::class)->promote());

        Setting::put('home.lead_id', $home->id, $editor->id);
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($home));
        $this->assertSame($article->url(), BreakingAlert::forBar()[0]['url'], 'breaking bar still informs readers');

        $alert = BreakingAlert::query()->firstOrFail();
        $this->signIn($editor)->post('/admin/breaking/'.$alert->id.'/end')->assertRedirect();
        $this->assertSame(0, app(BreakingPriority::class)->promote());
        $this->assertSame([], BreakingAlert::forBar());
    }

    public function test_stale_speculative_unverified_duplicate_domains_and_sports_are_not_promoted(): void
    {
        foreach ([
            ['title' => 'US could launch new military strikes on Iran'],
            ['publish_at' => now()->subHours(13)],
            ['members_only' => true],
            ['kind' => 'opinion'],
            ['status' => 'draft'],
        ] as $change) {
            $this->sources($this->report($change), ['reuters.com', 'apnews.com', 'bbc.com']);
        }
        $this->sources($this->report(), ['reuters.com', 'apnews.com', 'bbc.com'], false);
        $this->sources($this->report(), ['reuters.com', 'www.reuters.com', 'apnews.com']);
        $this->sources($this->report([], 'sports'), ['reuters.com', 'apnews.com', 'bbc.com']);
        $this->sources($this->report(['title' => 'Workers launch new strikes in London', 'excerpt' => 'The union announced industrial action.']), ['reuters.com', 'apnews.com', 'bbc.com']);

        $this->assertSame(0, app(BreakingPriority::class)->promote());
        $this->assertSame([], BreakingAlert::forBar());
    }

    public function test_engine_can_promote_a_verified_non_fallback_event_but_not_an_external_url(): void
    {
        $article = $this->report(['title' => 'Prime minister resigns after cabinet vote']);
        $this->sources($article, ['reuters.com', 'apnews.com']);
        $priority = app(BreakingPriority::class);
        $this->assertSame(0, $priority->promote());
        $this->assertSame(0, $priority->promote([['breaking' => true, 'site' => 'live', 'url' => 'https://example.invalid/news/'.$article->slug]]));
        $this->assertSame(0, $priority->promote([['breaking' => true, 'site' => 'review', 'url' => $article->url()]]));
        $this->assertSame(1, $priority->promote([['breaking' => true, 'site' => 'live', 'url' => $article->url()]]));
        $this->assertTrue(app(HomePage::class)->build()['lead']->is($article));
    }

    public function test_expiry_disable_retraction_and_manual_alert_precedence(): void
    {
        $article = $this->report();
        $this->sources($article, ['reuters.com', 'apnews.com', 'bbc.com']);
        $priority = app(BreakingPriority::class);
        $this->assertSame(1, $priority->promote());
        $editor = $this->staff();
        $manual = BreakingAlert::query()->create([
            'headline' => 'Editor-issued alert', 'level' => 'breaking', 'starts_at' => now()->subMinute(),
            'expires_at' => now()->addHour(), 'created_by' => $editor->id,
        ]);

        $this->assertSame('Editor-issued alert', BreakingAlert::forBar()[0]['headline']);
        config(['site.auto_breaking_news' => false]);
        $this->assertCount(1, BreakingAlert::forBar());
        $this->assertSame([], BreakingAlert::leadIds());
        config(['site.auto_breaking_news' => true]);

        $article->corrections()->create(['type' => 'retraction', 'note' => 'Report withdrawn.', 'published_at' => now(), 'user_id' => $editor->id]);
        $this->assertCount(1, BreakingAlert::forBar());
        $this->assertSame([], BreakingAlert::leadIds());
        $manual->update(['ended_at' => now()]);
        $this->travel(4)->hours();
        $this->assertSame([], BreakingAlert::forBar());
        $this->assertSame(0, $priority->promote());
    }

    public function test_expired_alert_never_reappears_and_a_manual_replacement_suppresses_it(): void
    {
        $article = $this->report();
        $this->sources($article, ['reuters.com', 'apnews.com', 'bbc.com']);
        $priority = app(BreakingPriority::class);
        $this->assertSame(1, $priority->promote());
        $editor = $this->staff();
        $replacement = BreakingAlert::query()->create([
            'headline' => 'Manual replacement', 'level' => 'breaking', 'article_id' => $article->id,
            'starts_at' => now(), 'expires_at' => now()->addHour(), 'created_by' => $editor->id,
        ]);

        $this->assertCount(1, BreakingAlert::forBar());
        $this->assertSame('Manual replacement', BreakingAlert::forBar()[0]['headline']);
        $replacement->update(['ended_at' => now()]);
        $this->assertSame([], BreakingAlert::forBar(), 'ending the replacement does not revive the automatic alert');
        $this->travel(4)->hours();
        $this->assertSame(0, $priority->promote());
        $this->assertSame([], BreakingAlert::leadIds());
    }

    public function test_auto_only_evidence_must_match_a_passing_package(): void
    {
        $article = $this->report();
        $this->publishProof($article, $this->sources($article, ['reuters.com', 'apnews.com', 'bbc.com'], false), false);
        $this->assertSame(0, app(BreakingPriority::class)->promote());
    }

    public function test_engine_delay_alert_is_deduplicated_and_never_switches_on_publication(): void
    {
        $editor = $this->staff();
        Notification::fake();
        config(['news_engine.url' => 'https://engine.invalid', 'news_engine.key' => 'test-only']);
        Http::fake(['https://engine.invalid/v1/state' => Http::response([
            'last_turn' => now()->timestamp, 'settings' => ['publish' => false], 'problems' => [],
            'sources' => [], 'ai' => [], 'desks' => [], 'waiting' => [], 'next' => [], 'wait' => [],
            'chosen' => [
                ['event' => 19, 'breaking' => true, 'site' => 'review', 'chosen_at' => now()->subMinutes(31)->timestamp],
                ['event' => 20, 'breaking' => true, 'site' => 'live', 'chosen_at' => now()->subHour()->timestamp],
            ],
        ])]);
        $priority = app(BreakingPriority::class);
        $this->assertSame(['promoted' => 0, 'delayed' => 1], $priority->run());
        $this->assertSame(['promoted' => 0, 'delayed' => 0], $priority->run());
        Notification::assertSentToTimes($editor, NewsroomNotice::class, 1);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertSame(0, Article::query()->count());
        $this->assertSame(0, BreakingAlert::query()->count());
    }
}
