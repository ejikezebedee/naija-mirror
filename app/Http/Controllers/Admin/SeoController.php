<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\RunSeoAudit;
use App\Services\AuditLogger;
use App\Services\Seo\RelatedStories;
use App\Services\Seo\SearchPerformance;
use App\Services\Seo\SeoAuditor;
use App\Services\Seo\SeoReports;
use App\Services\Seo\SiteChecker;
use App\Services\Seo\SitemapService;
use App\Support\EditorialSections;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SeoController
{
    /** Newest stories whose automatic links the SEO page counts. */
    public const LINK_SAMPLE = 50;

    public function audit(SeoAuditor $auditor, SitemapService $sitemaps, SeoReports $reports, SearchPerformance $search, RelatedStories $related): View
    {
        Gate::authorize('seo.manage');

        return view('admin.seo', $auditor->run() + [
            'shards' => $sitemaps->index(),
            'latestReport' => $reports->list(1)[0] ?? null,
            // Register item ENG-08: figures from real data only (Search Console rows, the site's own stories and links).
            'searchPerformance' => $search->summary(),
            'editorialSections' => EditorialSections::status(),
            'internalLinks' => $related->coverage(self::LINK_SAMPLE),
        ]);
    }

    /** The SEO centre: stored seo:audit reports, their history and one report's findings, filtered. */
    public function reports(Request $request, SeoReports $reports): View
    {
        Gate::authorize('seo.manage');
        $history = $reports->list();
        // Only plain text values count: "?report[]=x" or "?q[]=x" are ignored, not an error.
        $text = fn (string $key): ?string => is_string($value = $request->query($key)) ? $value : null;
        $name = $text('report') ?? ($history[0]['name'] ?? '');
        $report = $name === '' ? null : $reports->load($name);
        abort_if($name !== '' && $report === null, 404);

        $filters = [
            'severity' => in_array($text('severity'), ['error', 'warn', 'info'], true) ? $text('severity') : null,
            'check' => in_array($text('check'), SiteChecker::CHECKS, true) ? $text('check') : null,
            'q' => mb_substr($text('q') ?? '', 0, 100),
        ];

        return view('admin.seo-reports', [
            'history' => $history,
            'report' => $report,
            'name' => $name,
            'filters' => $filters,
            'findings' => $report ? $reports->filter($report, $filters) : [],
            'checks' => SiteChecker::CHECKS,
            'running' => ! RateLimiter::remaining(self::runKey(), 1),
        ]);
    }

    /** Download one report as JSON, Markdown or CSV (findings, formula-safe). Recorded in the audit log. */
    public function export(SeoReports $reports, AuditLogger $audit, string $name, string $format): Response
    {
        Gate::authorize('seo.manage');
        abort_unless(in_array($format, ['json', 'md', 'csv'], true), 404);
        $report = $reports->load($name);
        abort_if($report === null, 404);
        $audit->record('seo.report.exported', null, ['report' => $name, 'format' => $format]);

        $file = 'naija-mirror-seo-'.$name.'.'.$format;
        if ($format === 'json') {
            return response()->json($report, 200, ['Content-Disposition' => 'attachment; filename="'.$file.'"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($format === 'md') {
            return response((string) $reports->markdown($name), 200, ['Content-Type' => 'text/markdown; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$file.'"']);
        }

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['severity', 'check', 'code', 'address', 'finding', 'fingerprint']);
            foreach ($report['findings'] as $f) {
                fputcsv($out, array_map(self::csvSafe(...), [$f['severity'], $f['check'], $f['code'], $f['url'], $f['message'], $f['fingerprint']]));
            }
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Queue a full seo:audit run (the queue worker runs it; its own lock stops two runs at once). At most one request
     * every 15 minutes for the whole site. Recorded in the audit log.
     */
    public function run(AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('seo.manage');
        // One run per 15 minutes for the whole site. hit() counts atomically, so two clicks at the same moment cannot
        // both pass; the slot is given back if the job could not be queued.
        if (RateLimiter::hit(self::runKey(), 900) > 1) {
            return back()->with('message', 'A check was started in the last 15 minutes. Its report appears here when it finishes.');
        }
        try {
            RunSeoAudit::dispatch();
        } catch (Throwable $e) {
            RateLimiter::clear(self::runKey());
            report($e);

            return back()->with('message', 'The checks could not be started (the queue did not accept them). Please try again later.');
        }
        $audit->record('seo.audit.queued', null, ['limit' => RunSeoAudit::LIMIT]);

        return back()->with('message', 'Checks started. The report appears here when they finish (usually within a few minutes).');
    }

    /** Neutralise spreadsheet formula injection in exported text cells (as the analytics export does). */
    private static function csvSafe(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private static function runKey(): string
    {
        return 'seo-audit-run';
    }
}
