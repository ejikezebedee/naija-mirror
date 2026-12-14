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
        $messages = array_column($this->latestReport()['findings'], 'message');
        $this->assertContains('Links to an article that is not public: /news/still-a-draft', $messages);
    }

    public function test_a_link_or_schema_address_on_a_movement_website_is_an_error_and_is_never_fetched(): void
    {
        $author = $this->staff(Role::Editor, ['profile_links' => [['label' => 'Website', 'url' => 'https://www.ipob.org/about']]]);
        $this->published($author, $this->category('audit-desk'), ['title' => 'Story by a profile with a bad link']);

        $this->artisan('seo:audit', ['--only' => ['links', 'schema'], '--fail-on' => 'error'])->assertExitCode(1);

        $findings = collect($this->latestReport()['findings']);
        $this->assertTrue($findings->contains(fn ($f) => $f['code'] === 'link.movement-site' && str_contains($f['url'], '/authors/')));
        $this->assertTrue($findings->contains(fn ($f) => $f['code'] === 'schema.movement-address'));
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
