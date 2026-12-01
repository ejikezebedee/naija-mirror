<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Services\Analytics\TrafficSource;
use App\Services\Analytics\Tracker;
use App\Services\Analytics\UserAgentInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** First-party reader analytics: the beacon, what it counts, what it refuses, and the dashboard. */
class ReaderAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (Linux; Android 14; SM-A146B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

    private const LAPTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private function hit(array $data, string $ua = self::PHONE, string $ip = '102.89.1.10', array $headers = ['Sec-Fetch-Site' => 'same-origin']): TestResponse
    {
        $server = ['REMOTE_ADDR' => $ip, 'CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => $ua];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/hit', [], [], [], $server, json_encode($data));
    }

    private function site(): object
    {
        return DB::table('analytics_site_daily')->where('day', now()->toDateString())->first() ?? (object) ['views' => 0, 'visitors' => 0, 'completions' => 0, 'bot_views' => 0];
    }

    public function test_page_views_and_daily_visitors_are_counted(): void
    {
        $article = $this->published($this->staff(Role::Owner), null, ['slug' => 'budget-passes']);

        $this->hit(['t' => 'view', 'p' => '/news/budget-passes', 'r' => 'https://www.google.com/'])->assertNoContent();
        $this->hit(['t' => 'view', 'p' => '/news/budget-passes', 'r' => '']);
        $this->hit(['t' => 'view', 'p' => '/', 'r' => 'http://localhost/news/budget-passes']);
        $this->hit(['t' => 'view', 'p' => '/news/budget-passes', 'r' => 'https://l.facebook.com/'], self::LAPTOP, '41.58.2.2');

        $site = $this->site();
        $this->assertSame(4, (int) $site->views);
        $this->assertSame(2, (int) $site->visitors);
        $page = DB::table('analytics_pages_daily')->where('article_id', $article->id)->first();
        $this->assertSame(3, (int) $page->views);
        $this->assertSame(2, (int) $page->visitors);

        $sources = DB::table('analytics_dimensions_daily')->where('kind', 'source')->where('article_id', 0)->pluck('hits', 'value');
        $this->assertSame(['Google' => 1, TrafficSource::DIRECT => 1, 'Facebook' => 1], array_map('intval', $sources->all()));
        $devices = DB::table('analytics_dimensions_daily')->where('kind', 'device')->where('article_id', 0)->pluck('hits', 'value');
        $this->assertSame(['Mobile' => 1, 'Desktop' => 1], array_map('intval', $devices->all()));
        $this->assertSame(2, (int) DB::table('analytics_live')->count());
    }

    public function test_nothing_personal_is_stored(): void
    {
        $this->published($this->staff(Role::Owner), null, ['slug' => 'budget-passes']);
        $this->hit(['t' => 'view', 'p' => '/news/budget-passes', 'r' => ''], self::PHONE, '102.89.1.10');

        $dump = json_encode(collect(['analytics_site_daily', 'analytics_pages_daily', 'analytics_dimensions_daily', 'analytics_events_daily', 'analytics_marks', 'analytics_live'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()])->all());
        $this->assertStringNotContainsString('102.89.1.10', $dump);
        $this->assertStringNotContainsString('Android 14', $dump);
        $this->assertEmpty(DB::table('analytics_live')->where('visitor', 'like', '%102.89%')->get());
    }

    public function test_robots_unknown_pages_and_other_sites_are_not_counted(): void
    {
        $this->published($this->staff(Role::Owner), null, ['slug' => 'budget-passes']);
        $draft = $this->article($this->staff(Role::Owner), null, ['slug' => 'secret-draft']);

        $this->hit(['t' => 'view', 'p' => '/news/budget-passes'], 'Googlebot/2.1 (+http://www.google.com/bot.html)');
        $this->hit(['t' => 'view', 'p' => '/news/secret-draft']);
        $this->hit(['t' => 'view', 'p' => '/admin']);
        $this->hit(['t' => 'view', 'p' => '/not/a/page']);
        $this->hit(['t' => 'view', 'p' => '/news/budget-passes'], self::PHONE, '102.89.1.10', ['Sec-Fetch-Site' => 'cross-site'])->assertNoContent();
        $this->hit(['t' => 'view', 'p' => '/news/budget-passes'], self::PHONE, '102.89.1.10', ['Origin' => 'https://evil.example'])->assertNoContent();
        $this->hit(['t' => 'nonsense', 'p' => '/news/budget-passes']);

        $site = $this->site();
        $this->assertSame(0, (int) $site->views);
        $this->assertSame(1, (int) $site->bot_views);
        $this->assertSame(0, DB::table('analytics_pages_daily')->count());
        $this->assertNotNull($draft);
    }

    public function test_clicks_shares_plays_and_reads_are_counted(): void
    {
        $owner = $this->staff(Role::Owner);
        $story = $this->published($owner, null, ['slug' => 'budget-passes']);
        $this->published($owner, null, ['slug' => 'other-story']);

        $this->hit(['t' => 'link', 'p' => '/', 'l' => 'Home: Lead story', 'h' => '/news/budget-passes']);
        $this->hit(['t' => 'link', 'p' => '/', 'l' => '<script>', 'h' => '/news/other-story']);
        $this->hit(['t' => 'link', 'p' => '/', 'l' => 'Menu', 'h' => '/not/a/page']);
        $this->hit(['t' => 'share', 'p' => '/news/budget-passes', 'l' => 'whatsapp']);
        $this->hit(['t' => 'share', 'p' => '/news/budget-passes', 'l' => 'myspace']);
        $this->hit(['t' => 'outbound', 'p' => '/news/budget-passes', 'h' => 'https://www.inecnigeria.org/results?x=1']);
        $this->hit(['t' => 'outbound', 'p' => '/news/budget-passes', 'h' => 'javascript:alert(1)']);
        $this->hit(['t' => 'play', 'p' => '/news/budget-passes']);
        $this->hit(['t' => 'play', 'p' => '/news/budget-passes']);
        $this->hit(['t' => 'read', 'p' => '/news/budget-passes']);
        $this->hit(['t' => 'read', 'p' => '/news/budget-passes']);

        $events = DB::table('analytics_events_daily')->orderBy('id')->get(['kind', 'label', 'target', 'hits', 'article_id']);
        $this->assertEquals([
            ['link', 'Home: Lead story', '/news/budget-passes', 1, 0],
            ['link', 'Page', '/news/other-story', 1, 0],
            ['share', 'whatsapp', '', 1, $story->id],
            ['outbound', '', 'inecnigeria.org', 1, $story->id],
            ['play', 'podcast', '', 1, $story->id],
        ], $events->map(fn ($e) => [$e->kind, $e->label, $e->target, (int) $e->hits, (int) $e->article_id])->all());
        $this->assertSame(1, (int) $this->site()->completions);
    }

    public function test_counting_works_when_only_the_site_host_is_trusted(): void
    {
        // Production uses cached (compiled) routes, whose matcher reads the host, and trusts only its own host name
        // (TrustHosts). Together they made every count fail silently on staging on 2026-12-01.
        $router = app('router');
        $router->setCompiledRoutes($router->getRoutes()->compile());
        config(['app.url' => 'https://news.example.test']);
        \Symfony\Component\HttpFoundation\Request::setTrustedHosts(['^news\.example\.test$']);
        try {
            $this->published($this->staff(Role::Owner), null, ['slug' => 'budget-passes']);
            $this->assertSame(['/news/budget-passes', DB::table('articles')->value('id')], app(Tracker::class)->resolve('/news/budget-passes'));
            $this->assertSame(['/', null], app(Tracker::class)->resolve('/'));
        } finally {
            \Symfony\Component\HttpFoundation\Request::setTrustedHosts([]);
        }
    }

    public function test_tracking_script_is_offered_to_readers_but_not_to_signed_in_staff(): void
    {
        $this->get('/')->assertOk()->assertSee('name="nm-analytics"', false);
        $this->signIn($this->staff(Role::Owner))->get('/')->assertOk()->assertDontSee('name="nm-analytics"', false);
    }

    public function test_beacon_sets_no_cookies(): void
    {
        $response = $this->hit(['t' => 'view', 'p' => '/']);
        $response->assertNoContent();
        $this->assertEmpty($response->headers->getCookies());
    }

    public function test_prune_removes_old_marks_and_live_rows_and_the_salt_is_not_in_the_database(): void
    {
        $this->hit(['t' => 'view', 'p' => '/']);
        DB::table('analytics_marks')->insert(['day' => now()->subDays(3)->toDateString(), 'mark' => sha1('x')]);
        DB::table('analytics_live')->insert(['visitor' => sha1('old'), 'path' => '/', 'seen_at' => now()->subHours(2)]);

        Tracker::prune();

        $this->assertSame(0, DB::table('analytics_marks')->where('day', '<', now()->subDay()->toDateString())->count());
        $this->assertSame(1, DB::table('analytics_live')->count());
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('analytics_salts'));
        $this->assertNotNull(\Illuminate\Support\Facades\Cache::get('analytics:salt:'.now()->toDateString()));
    }

    public function test_made_up_pages_and_campaign_tags_do_not_create_rows(): void
    {
        $this->published($this->staff(Role::Owner), null, ['slug' => 'budget-passes']);
        $this->category('politics');

        $this->hit(['t' => 'view', 'p' => '/topics/'.str_repeat('x', 200)]);
        $this->hit(['t' => 'view', 'p' => '/sections/no-such-section']);
        $this->hit(['t' => 'view', 'p' => '/sections/politics', 'u' => 'my-own-made-up-tag']);
        $this->hit(['t' => 'link', 'p' => '/', 'l' => 'Menu', 'h' => '/topics/made-up']);

        $this->assertSame(['/sections/politics'], DB::table('analytics_pages_daily')->pluck('path')->all());
        $this->assertSame(['Other campaign'], DB::table('analytics_dimensions_daily')->where('kind', 'source')->where('article_id', 0)->pluck('value')->all());
        $this->assertSame(0, DB::table('analytics_events_daily')->count());
    }

    public function test_new_values_beyond_the_daily_limit_are_grouped_as_other(): void
    {
        $this->published($this->staff(Role::Owner), null, ['slug' => 'budget-passes']);
        $day = now()->toDateString();
        $rows = [];
        for ($i = 0; $i < Tracker::MAX_VALUES_PER_DAY; $i++) {
            $rows[] = ['day' => $day, 'article_id' => 0, 'kind' => 'source', 'value' => 'site'.$i.'.example', 'hits' => 1];
        }
        DB::table('analytics_dimensions_daily')->insert($rows);

        $this->hit(['t' => 'view', 'p' => '/news/budget-passes', 'r' => 'https://one-more.example/']);

        $this->assertTrue(DB::table('analytics_dimensions_daily')->where('kind', 'source')->where('article_id', 0)->where('value', 'Other')->exists());
        $this->assertFalse(DB::table('analytics_dimensions_daily')->where('value', 'one-more.example')->where('article_id', 0)->exists());
    }

    public function test_dashboard_shows_stories_topics_sources_and_story_detail(): void
    {
        $owner = $this->staff(Role::Owner);
        $story = $this->published($owner, $this->category('politics'), ['slug' => 'budget-passes', 'title' => 'Budget passes second reading']);
        $this->hit(['t' => 'view', 'p' => '/news/budget-passes', 'r' => 'https://www.google.com/']);
        $this->hit(['t' => 'share', 'p' => '/news/budget-passes', 'l' => 'whatsapp']);

        $this->signIn($owner)->get('/admin/analytics')->assertOk()
            ->assertSee('Stories doing best')->assertSee('Budget passes second reading')
            ->assertSee('Topics doing best')->assertSee('Politics')
            ->assertSee('Google')->assertSee('WhatsApp')->assertSee('on the site now');

        $this->signIn($owner)->get('/admin/analytics?article='.$story->id)->assertOk()
            ->assertSee('Readers: Budget passes second reading')->assertSee('Back to the whole site');

        $csv = $this->signIn($owner)->get('/admin/analytics/export?source=readers')->assertOk()->streamedContent();
        $this->assertStringContainsString('/news/budget-passes', $csv);
    }

    public function test_authors_cannot_see_analytics(): void
    {
        $this->signIn($this->staff(Role::Author))->get('/admin/analytics')->assertForbidden();
    }

    public function test_sources_devices_and_browsers_are_named(): void
    {
        $this->assertSame('Google', TrafficSource::classify('https://www.google.com.ng/', null, 'thenaijamirror.com'));
        $this->assertSame('Google', TrafficSource::classify('android-app://com.google.android.googlequicksearchbox/', null, 'thenaijamirror.com'));
        $this->assertSame('Email', TrafficSource::classify('https://mail.google.com/', null, 'thenaijamirror.com'));
        $this->assertSame('X (Twitter)', TrafficSource::classify('https://t.co/abc', null, 'thenaijamirror.com'));
        $this->assertSame('ft.co', TrafficSource::classify('https://ft.co/abc', null, 'thenaijamirror.com'));
        $this->assertSame('WhatsApp', TrafficSource::classify('', 'whatsapp', 'thenaijamirror.com'));
        $this->assertSame('Nairaland', TrafficSource::classify('https://www.nairaland.com/123', null, 'thenaijamirror.com'));
        $this->assertNull(TrafficSource::classify('https://www.thenaijamirror.com/', null, 'thenaijamirror.com'));
        $this->assertSame(TrafficSource::DIRECT, TrafficSource::classify(null, null, 'thenaijamirror.com'));

        $this->assertSame('Mobile', UserAgentInfo::device(self::PHONE));
        $this->assertSame('Desktop', UserAgentInfo::device(self::LAPTOP));
        $this->assertSame('Facebook app', UserAgentInfo::browser('Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36 [FBAN/EMA;FBAV/400.0]'));
        $this->assertSame('Opera Mini', UserAgentInfo::browser('Opera/9.80 (Android; Opera Mini/36.2.2254/119.132; U; id) Presto/2.12.423 Version/12.16'));
        $this->assertSame('Android', UserAgentInfo::os(self::PHONE));
    }
}
