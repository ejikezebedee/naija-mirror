<?php

namespace Tests\Feature;

use App\Console\Commands\SeoAuditCommand;
use App\Enums\Role;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The SEO centre (/admin/seo/reports): the stored seo:audit reports, their history, filters, downloads and a queued
 * run. Reports are written by the real command here; nothing outside the app is involved.
 */
class SeoReportsCentreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        RateLimiter::clear('seo-audit-run');
    }

    private function writeReport(array $findings): string
    {
        $name = now()->format('Ymd-His').'-audit';
        Storage::put(SeoAuditCommand::DIRECTORY.'/'.$name.'.json', json_encode([
            'schema' => 'naija-mirror-seo-report/1', 'generated_at' => now()->toIso8601String(), 'site' => 'http://localhost',
            'checks' => ['sitemaps', 'pages', 'schema', 'links', 'images', 'content'], 'limit' => 200, 'duration_seconds' => 1.0,
            'stats' => ['pages_rendered' => 3, 'sitemap_urls' => 3, 'news_urls' => 0, 'internal_links' => 0, 'outside_links' => 0],
            'totals' => ['error' => 1, 'warn' => 1, 'info' => 0], 'findings' => $findings, 'comparison' => null,
        ]));
        Storage::put(SeoAuditCommand::DIRECTORY.'/'.$name.'.md', '# SEO report');

        return $name;
    }

    public function test_editors_see_the_latest_report_its_history_and_can_filter_findings(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->get(route('admin.seo.reports'))->assertOk()->assertSee('No reports yet');

        $this->published($editor, $this->category('centre-desk'), ['title' => 'A story to check']);
        $this->artisan('seo:audit')->assertExitCode(0);
        $this->travel(2)->seconds();
        $name = $this->writeReport([
            ['severity' => 'error', 'check' => 'links', 'code' => 'link.broken', 'url' => 'http://localhost/news/gone', 'message' => 'Linked from the home page but answers 404.', 'fingerprint' => 'aaaa'],
            ['severity' => 'warn', 'check' => 'images', 'code' => 'image.alt', 'url' => 'http://localhost/', 'message' => 'Image without alt text.', 'fingerprint' => 'bbbb'],
        ]);

        $page = $this->signIn($editor)->get(route('admin.seo.reports'))->assertOk();
        $page->assertSee('Linked from the home page but answers 404.')->assertSee('Image without alt text.')->assertSee('History');
        $this->assertCount(2, $page->viewData('history'));

        $this->get(route('admin.seo.reports', ['report' => $name, 'severity' => 'error']))->assertOk()
            ->assertSee('answers 404')->assertDontSee('Image without alt text.');
        $this->get(route('admin.seo.reports', ['report' => $name, 'check' => 'images', 'q' => 'ALT']))->assertOk()
            ->assertSee('Image without alt text.')->assertDontSee('answers 404');
        // Unknown filter values are ignored, not trusted.
        $this->get(route('admin.seo.reports', ['report' => $name, 'severity' => 'nonsense']))->assertOk()->assertSee('answers 404');

        $this->get(route('admin.seo'))->assertOk()->assertSee('Open SEO reports');
    }

    public function test_only_report_files_can_be_named_and_reading_needs_seo_access(): void
    {
        $editor = $this->staff(Role::Editor);
        $name = $this->writeReport([]);
        Storage::put('secret.json', '{"schema":"naija-mirror-seo-report/1","findings":[]}');

        $this->signIn($editor)->get(route('admin.seo.reports', ['report' => '../secret']))->assertNotFound();
        $this->get(route('admin.seo.reports', ['report' => '20990101-000000-audit']))->assertNotFound();
        $this->get('/admin/seo/reports/..%2Fsecret.json')->assertNotFound();
        $this->get('/admin/seo/reports/'.$name.'.php')->assertNotFound();

        $this->signIn($this->staff(Role::Author))->get(route('admin.seo.reports'))->assertForbidden();
        $this->get(route('admin.seo.reports.export', [$name, 'json']))->assertForbidden();
        $this->post(route('admin.seo.reports.run'))->assertForbidden();
    }

    public function test_downloads_are_complete_formula_safe_and_recorded(): void
    {
        $editor = $this->staff(Role::Editor);
        $name = $this->writeReport([
            ['severity' => 'error', 'check' => 'content', 'code' => 'article', 'url' => 'http://localhost/news/x', 'message' => '=HYPERLINK("http://bad")', 'fingerprint' => 'cccc'],
        ]);

        $csv = $this->signIn($editor)->get(route('admin.seo.reports.export', [$name, 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('severity,check,code,address,finding,fingerprint', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(", $csv);

        $json = $this->get(route('admin.seo.reports.export', [$name, 'json']))->assertOk()->assertHeader('Content-Disposition');
        $this->assertSame('cccc', $json->json('findings.0.fingerprint'));
        $this->get(route('admin.seo.reports.export', [$name, 'md']))->assertOk()->assertSee('# SEO report');

        $this->assertSame(3, AuditLog::query()->where('event', 'seo.report.exported')->count());
    }

    public function test_run_now_queues_one_audit_at_most_every_fifteen_minutes(): void
    {
        Queue::fake();
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->from(route('admin.seo.reports'))->post(route('admin.seo.reports.run'))
            ->assertRedirect(route('admin.seo.reports'))->assertSessionHas('message', fn ($m) => str_contains($m, 'Checks started'));
        $this->post(route('admin.seo.reports.run'))->assertSessionHas('message', fn ($m) => str_contains($m, 'last 15 minutes'));

        Queue::assertPushed(\Illuminate\Foundation\Console\QueuedCommand::class, 1);
        $this->assertSame(1, AuditLog::query()->where('event', 'seo.audit.queued')->count());
        $this->get(route('admin.seo.reports'))->assertSee('Checks started recently');
    }
}
