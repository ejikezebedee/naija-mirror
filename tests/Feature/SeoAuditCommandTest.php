<?php

namespace Tests\Feature;

use App\Console\Commands\SeoAuditCommand;
use App\Enums\Role;
use App\Services\Seo\SiteChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * seo:* commands (SEO programme, phase 13): deterministic, read-only checks that render pages inside the application,
 * fetch nothing from outside, write JSON and Markdown reports and compare with the previous run.
 */
class SeoAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.indexable' => true]);
        Storage::fake();
        Http::fake();
    }

    /** @return array<string, mixed> the newest saved report */
    private function latestReport(): array
    {
        $file = collect(Storage::files(SeoAuditCommand::DIRECTORY))->filter(fn ($f) => str_ends_with($f, '.json'))->sortDesc()->first();
        $this->assertNotNull($file, 'no report written');

        return json_decode((string) Storage::get($file), true);
    }

    public function test_a_full_audit_writes_json_and_markdown_and_fetches_nothing_outside(): void
    {
        $author = $this->staff(Role::Editor);
        $this->published($author, $this->category('audit-desk'), [
            'title' => 'Assembly debates the water bill',
            'excerpt' => 'Members of the state assembly debated a bill on water supply and asked the commissioner to appear on Tuesday.',
            'sources' => 'Order paper of the House, 14 December 2026',
            'body_format' => 'markdown',
            'body' => 'Read [an outside report](https://www.premiumtimesng.com/news/water-bill) for background.',
        ]);

        $this->artisan('seo:audit', ['--limit' => 50])->assertExitCode(0);

        $report = $this->latestReport();
        $this->assertSame('naija-mirror-seo-report/1', $report['schema']);
        $this->assertSame(SiteChecker::CHECKS, $report['checks']);
        $this->assertGreaterThan(0, $report['stats']['sitemap_urls']);
        $this->assertGreaterThan(0, $report['stats']['pages_rendered']);
        $this->assertGreaterThan(0, $report['stats']['outside_links']);
        $this->assertNull($report['comparison']);
        foreach ($report['findings'] as $finding) {
            $this->assertSame(['severity', 'check', 'code', 'url', 'message', 'fingerprint'], array_keys($finding));
        }
        $markdown = collect(Storage::files(SeoAuditCommand::DIRECTORY))->first(fn ($f) => str_ends_with($f, '.md'));
        $this->assertStringContainsString('nothing outside it was fetched', (string) Storage::get($markdown));

        Http::assertNothingSent();
    }

    public function test_broken_links_and_unpublished_targets_are_errors_and_fail_on_error_exits_1(): void
    {
        $author = $this->staff(Role::Editor);
        $draft = $this->article($author, $this->category('audit-desk'), ['slug' => 'still-a-draft']);
        $this->published($author, $this->category('audit-desk'), [
            'title' => 'Story with a bad link',
            'body_format' => 'markdown',
            'body' => "See [the draft](/news/{$draft->slug}) and [a missing page](/sections/no-such-section).",
        ]);

        $this->artisan('seo:audit', ['--fail-on' => 'error'])->assertExitCode(1);

        $codes = array_column($this->latestReport()['findings'], 'code');
        $this->assertContains('link.broken', $codes);
        // The wording comes from the story checks (PR 67 says "story" where main says "article"); the point is the same.
        $messages = collect(array_column($this->latestReport()['findings'], 'message'));
        $this->assertTrue($messages->contains(fn ($m) => (bool) preg_match('#^Links to an? (article|story) that is not public: /news/still-a-draft$#', $m)), $messages->implode("\n"));
    }

    public function test_a_link_or_schema_address_on_a_movement_website_is_an_error_and_is_never_fetched(): void
    {
        $author = $this->staff(Role::Editor, ['profile_links' => [['label' => 'Website', 'url' => 'https://www.ipob.org/about']]]);
        $story = $this->published($author, $this->category('audit-desk'), ['title' => 'Story by a profile with a bad link']);
        \App\Models\Setting::put('page.about', 'Read [their own account](https://www.ipob.org/about) of it.');
        // Since PR 64 the author page leaves such a profile link out (ProfileLinks::shown), and staff-typed page text is
        // filtered the same way (StaffPageText), so no page of the site carries the link for the audit to find.
        $this->get($author->publicUrl())->assertOk()->assertDontSee('ipob.org');
        $this->get('/about')->assertOk()->assertDontSee('ipob.org')->assertSee('Read their own account of it.');

        $this->artisan('seo:audit', ['--only' => ['links', 'schema']])->assertExitCode(0);

        $findings = collect($this->latestReport()['findings']);
        $this->assertFalse($findings->contains(fn ($f) => $f['code'] === 'link.movement-site'), $findings->toJson());

        // The link check itself still reports one wherever it reaches a page, without following or repeating it.
        $checker = app(\App\Services\Seo\SiteChecker::class);
        $found = \Closure::bind(function () {
            $this->findings = [];
            $stats = ['outside_links' => 0, 'internal_links' => 0];
            $this->checkLinks([[url('/some-page'), 'https://www.ipob.org/about'], [url('/some-page'), 'https://example.com/fine']], 10, $stats);

            return $this->findings;
        }, $checker, \App\Services\Seo\SiteChecker::class)();
        $this->assertSame(['link.movement-site'], array_column($found, 'code'));
        $this->assertStringNotContainsString('ipob.org', json_encode($found, JSON_UNESCAPED_SLASHES));
        // The schema check reports a movement address only if one reaches the page's structured data. Once the schema
        // builder strips such addresses itself (PR 66), there is nothing to report, and that is the outcome that matters:
        // either way, no structured data on the site carries the address without an error saying so.
        $schemaHasAddress = false;
        foreach ([url('/'), $author->publicUrl(), $story->url()] as $page) {
            preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', (string) $this->get($page)->getContent(), $blocks);
            $schemaHasAddress = $schemaHasAddress || str_contains(implode('', $blocks[1]), 'ipob.org');
        }
        $this->assertSame($schemaHasAddress, $findings->contains(fn ($f) => $f['code'] === 'schema.movement-address'));
        $this->assertFalse($findings->contains(fn ($f) => str_contains($f['url'].$f['message'], 'ipob.org')), 'the report itself never repeats the address');
        Http::assertNothingSent();
    }

    public function test_rendering_pages_for_checks_never_counts_as_a_reading(): void
    {
        config(['site.page_cache' => true]);
        $author = $this->staff(Role::Editor);
        $story = $this->published($author, $this->category('audit-desk'), ['title' => 'Counted only for readers']);

        $this->artisan('seo:audit', ['--only' => ['pages', 'links'], '--no-save' => true])->assertExitCode(0);
        $this->artisan('seo:audit', ['--only' => ['pages', 'links'], '--no-save' => true])->assertExitCode(0);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('article_views')->count());

        // Readers are still counted afterwards: the real counter is back.
        $this->get($story->url())->assertOk();
        $this->assertSame(1, (int) \Illuminate\Support\Facades\DB::table('article_views')->where('article_id', $story->id)->value('views'));
    }

    public function test_checking_a_link_to_an_old_address_counts_no_redirect_hit(): void
    {
        $moved = \App\Models\Redirect::query()->create(['source_path' => '/old-page', 'target' => '/about', 'status_code' => 301]);
        $this->published($this->staff(Role::Editor), $this->category('audit-desk'), [
            'title' => 'Story linking an old address',
            'body_format' => 'markdown',
            'body' => 'See [the old page](/old-page).',
        ]);

        $this->artisan('seo:audit', ['--only' => ['links']])->assertExitCode(0);

        // The link was checked (it forwards), but the Redirects page still shows real visits only.
        $this->assertContains(url('/old-page'), array_column(array_filter($this->latestReport()['findings'], fn ($f) => $f['code'] === 'link.redirects'), 'url'));
        $this->assertSame(0, $moved->fresh()->hits);
        $this->assertNull($moved->fresh()->last_hit_at);

        // A reader's visit is still counted.
        $this->get('/old-page')->assertRedirect(url('/about'));
        $this->assertSame(1, $moved->fresh()->hits);
    }

    public function test_uploaded_and_public_files_are_looked_up_on_disk_not_rendered(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('podcast/episode-one.mp3', 'audio');
        $this->published($this->staff(Role::Editor), $this->category('audit-desk'), [
            'title' => 'Story linking files',
            'body_format' => 'markdown',
            'body' => 'Listen to [the episode](/storage/podcast/episode-one.mp3), [a lost one](/storage/podcast/lost.mp3) and see [the icon](/favicon.ico).',
        ]);

        $this->artisan('seo:audit', ['--only' => ['links'], '--fail-on' => 'error'])->assertExitCode(1);

        $broken = array_filter($this->latestReport()['findings'], fn ($f) => $f['code'] === 'link.broken');
        $this->assertSame([url('/storage/podcast/lost.mp3')], array_values(array_column($broken, 'url')));
        $this->assertStringContainsString('the file is not on the server', array_values($broken)[0]['message']);

        // With the file back, the same run passes.
        Storage::disk('public')->put('podcast/lost.mp3', 'audio');
        $this->artisan('seo:audit', ['--only' => ['links'], '--fail-on' => 'error'])->assertExitCode(0);
    }

    public function test_a_limited_run_checks_the_newest_stories_not_the_oldest(): void
    {
        $author = $this->staff(Role::Editor);
        $desk = $this->category('audit-desk');
        // Created oldest first, as on the live site: the sitemap lists them by id, oldest first.
        $stories = [];
        foreach (range(8, 1) as $daysAgo) {
            $stories[] = $this->published($author, $desk, ['slug' => 'story-'.$daysAgo.'-days-ago', 'publish_at' => now()->subDays($daysAgo), 'first_published_at' => now()->subDays($daysAgo)]);
        }
        $newest = end($stories);

        $pages = (new \ReflectionMethod(SiteChecker::class, 'pagesToCheck'))->invoke(app(SiteChecker::class), $this->sitemapAddresses(), 6);

        $this->assertCount(6, $pages);
        $this->assertContains($newest->url(), $pages);
        $this->assertContains(url('/'), $pages, 'the home page is always checked');
        $this->assertNotContains($stories[0]->url(), $pages, 'the oldest story waits for a larger run');
        $this->assertSame(['story-1-days-ago', 'story-2-days-ago', 'story-3-days-ago'], array_values(array_map(fn ($u) => basename($u), array_filter($pages, fn ($u) => str_contains($u, '/news/')))));
    }

    /** @return list<string> every address in the sitemaps, in their stored order */
    private function sitemapAddresses(): array
    {
        $urls = [];
        $index = simplexml_load_string((string) $this->get('/sitemap.xml')->getContent());
        foreach ($index->sitemap as $shard) {
            $xml = simplexml_load_string((string) $this->get((string) $shard->loc)->getContent());
            foreach ($xml->url as $entry) {
                $urls[] = (string) $entry->loc;
            }
        }

        return $urls;
    }

    public function test_a_link_finding_keeps_its_fingerprint_when_another_page_links_first(): void
    {
        $author = $this->staff(Role::Editor);
        $desk = $this->category('audit-desk');
        $this->published($author, $desk, ['slug' => 'second-linker', 'body_format' => 'markdown', 'body' => 'See [gone](/sections/no-such-section).']);
        $this->artisan('seo:audit', ['--only' => ['links']])->assertExitCode(0);
        $first = collect($this->latestReport()['findings'])->firstWhere('code', 'link.broken');

        $this->travel(1)->minutes();
        $this->published($author, $desk, ['slug' => 'a-first-linker', 'body_format' => 'markdown', 'body' => 'Also [gone](/sections/no-such-section).']);
        $this->artisan('seo:audit', ['--only' => ['links']])->assertExitCode(0);
        $report = $this->latestReport();
        $second = collect($report['findings'])->firstWhere('code', 'link.broken');

        $this->assertNotSame($first['message'], $second['message'], 'the message names the new first page');
        $this->assertSame($first['fingerprint'], $second['fingerprint']);
        // Not "1 new error and 1 resolved": the same broken link is the same finding.
        $this->assertSame(0, $report['comparison']['new_errors']);
        $this->assertSame(0, $report['comparison']['resolved']);
    }

    public function test_no_report_line_prints_an_address_naming_a_movement_site(): void
    {
        $author = $this->staff(Role::Editor);
        $this->published($author, $this->category('audit-desk'), [
            'title' => 'Story with odd images',
            'body_format' => 'markdown',
            'body' => "Text.\n\n[same site, odd query](/news/missing-page?ref=ipob.org)",
        ]);

        $this->artisan('seo:audit', ['--only' => ['links', 'images', 'pages']])->assertExitCode(0);

        $json = json_encode($this->latestReport());
        $this->assertStringNotContainsString('ipob', (string) $json);
        $markdown = collect(Storage::files(SeoAuditCommand::DIRECTORY))->first(fn ($f) => str_ends_with($f, '.md'));
        $this->assertStringNotContainsString('ipob', (string) Storage::get($markdown));
    }

    public function test_a_locked_run_with_fail_on_is_not_a_pass_and_check_order_does_not_matter(): void
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('seo:audit', 60);
        $this->assertTrue($lock->get());
        $this->artisan('seo:audit', ['--fail-on' => 'error'])->assertExitCode(3);
        $this->artisan('seo:audit')->assertExitCode(0);
        $lock->release();

        $this->artisan('seo:audit', ['--only' => ['links', 'pages']])->assertExitCode(0);
        $this->assertSame(['pages', 'links'], $this->latestReport()['checks']);
        $this->travel(2)->seconds();
        $this->artisan('seo:audit', ['--only' => ['pages', 'links']])->assertExitCode(0);
        $this->assertNotNull($this->latestReport()['comparison']);
    }

    public function test_a_second_run_reports_what_was_resolved(): void
    {
        $author = $this->staff(Role::Editor);
        $story = $this->published($author, $this->category('audit-desk'), ['title' => 'Unsourced story', 'sources' => null]);

        $this->artisan('seo:content-health')->assertExitCode(0);
        $this->assertContains('No sources cited.', array_column($this->latestReport()['findings'], 'message'));

        $story->forceFill(['sources' => 'Court ruling, 12 December 2026'])->save();
        $this->travel(2)->seconds();
        $this->artisan('seo:content-health')->assertExitCode(0);

        $comparison = $this->latestReport()['comparison'];
        $this->assertNotNull($comparison);
        $this->assertGreaterThanOrEqual(1, $comparison['resolved']);
        $this->assertNotContains('No sources cited.', array_column($this->latestReport()['findings'], 'message'));
    }

    public function test_sitemap_checks_pass_on_a_healthy_site(): void
    {
        $author = $this->staff(Role::Editor);
        $this->published($author, $this->category('audit-desk'), ['title' => 'Fresh report', 'first_published_at' => now()->subHour()]);

        $this->artisan('seo:validate-sitemaps', ['--fail-on' => 'error'])->assertExitCode(0);
        $report = $this->latestReport();
        $this->assertSame(['sitemaps'], $report['checks']);
        $this->assertSame(1, $report['stats']['news_urls']);
        $this->assertSame([], array_filter($report['findings'], fn ($f) => $f['severity'] === 'error'));
    }

    public function test_bad_options_are_refused_and_no_save_writes_nothing(): void
    {
        $this->artisan('seo:audit', ['--only' => ['everything']])->assertExitCode(2);
        $this->artisan('seo:audit', ['--fail-on' => 'info'])->assertExitCode(2);
        $this->artisan('seo:validate-schema', ['--no-save' => true])->assertExitCode(0);
        $this->assertSame([], Storage::files(SeoAuditCommand::DIRECTORY));
    }

    public function test_the_audit_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'seo:audit'));
        $this->assertCount(1, $events);
        $this->assertSame('10 5 * * *', $events->first()->expression);
    }
}
