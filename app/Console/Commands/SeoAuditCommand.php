<?php

namespace App\Console\Commands;

use App\Services\Seo\SiteChecker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * seo:audit (SEO programme, phase 13): runs the site checks and writes a JSON and a Markdown report to
 * the local disk's seo/reports folder (storage/app/private/seo/reports), comparing with the previous full report (new and resolved findings). Read only: it renders
 * pages inside the application, fetches nothing from outside and changes nothing. The narrower seo:* commands in
 * routes/console.php run one check each through this command.
 *
 * Exit code: 0; 1 when --fail-on is given and a finding at that severity or worse exists (for CI and alerts); 2 for bad
 * options; 3 when --fail-on is given but another run held the lock, so nothing was checked.
 */
class SeoAuditCommand extends Command
{
    public const DIRECTORY = 'seo/reports';

    /** Cache lock held while a run is in progress: only one run at a time. */
    public const LOCK = 'seo:audit';

    public const KEEP = 60;

    protected $signature = 'seo:audit
        {--only=* : run only these checks (sitemaps, pages, schema, links, images, content)}
        {--limit=200 : at most this many sitemap pages, link targets and stories}
        {--fail-on= : exit 1 when a finding at this severity or worse exists (error or warn)}
        {--no-save : print the summary only; write no report}';

    protected $description = 'Check sitemaps, pages, structured data, links, images and story quality; write JSON and Markdown reports (read only)';

    public function handle(SiteChecker $checker): int
    {
        $only = array_values(array_unique(array_filter((array) $this->option('only'))));
        $unknown = array_diff($only, SiteChecker::CHECKS);
        if ($unknown !== []) {
            $this->error('Unknown check(s): '.implode(', ', $unknown).'. Known: '.implode(', ', SiteChecker::CHECKS).'.');

            return 2;
        }
        // The same checks in any order are the same run, so their reports compare.
        $only = array_values(array_intersect(SiteChecker::CHECKS, $only));
        $failOn = $this->option('fail-on');
        if ($failOn !== null && ! in_array($failOn, ['error', 'warn'], true)) {
            $this->error('--fail-on must be "error" or "warn".');

            return 2;
        }
        $limit = max(1, min(5000, (int) $this->option('limit')));

        // Expires on its own after half an hour, so a run killed without reaching `finally` (a deploy, a crash) blocks
        // the next one for at most that long; a queued run that fails releases it at once (App\Jobs\RunSeoAudit).
        $lock = Cache::lock(self::LOCK, 1800);
        if (! $lock->get()) {
            $this->warn('Another seo:audit is running; try again when it has finished.');

            // With --fail-on the caller relies on the result: a run that checked nothing must not look like a pass.
            return $failOn !== null ? 3 : 0;
        }
        try {
            $started = microtime(true);
            $result = $checker->run($only, $limit);
            $report = [
                'schema' => 'naija-mirror-seo-report/1',
                'generated_at' => now()->toIso8601String(),
                'site' => (string) config('app.url'),
                'checks' => $only === [] ? SiteChecker::CHECKS : $only,
                'limit' => $limit,
                'duration_seconds' => round(microtime(true) - $started, 1),
                'stats' => $result['stats'],
                'totals' => $this->totals($result['findings']),
                'findings' => $result['findings'],
            ];
            $report['comparison'] = $this->compare($report);

            $this->summary($report);
            if (! $this->option('no-save')) {
                [$json, $markdown] = $this->save($report);
                $this->line('Report: '.Storage::path($json).' and '.Storage::path($markdown));
            }
        } finally {
            $lock->release();
        }

        $worst = ['error' => $report['totals']['error'], 'warn' => $report['totals']['error'] + $report['totals']['warn']];

        return $failOn !== null && $worst[$failOn] > 0 ? 1 : 0;
    }

    /**
     * @param  list<array{severity: string}>  $findings
     * @return array{error: int, warn: int, info: int}
     */
    private function totals(array $findings): array
    {
        $totals = ['error' => 0, 'warn' => 0, 'info' => 0];
        foreach ($findings as $finding) {
            $totals[$finding['severity']] = ($totals[$finding['severity']] ?? 0) + 1;
        }

        return $totals;
    }

    /** New and resolved findings against the newest earlier report of the same checks. */
    private function compare(array $report): ?array
    {
        $previous = $this->previous($report['checks']);
        if ($previous === null) {
            return null;
        }
        $before = array_column($previous['findings'] ?? [], null, 'fingerprint');
        $now = array_column($report['findings'], null, 'fingerprint');

        return [
            'previous_report' => $previous['generated_at'] ?? null,
            'new' => count(array_diff_key($now, $before)),
            'resolved' => count(array_diff_key($before, $now)),
            'new_errors' => count(array_filter(array_diff_key($now, $before), fn ($f) => $f['severity'] === 'error')),
        ];
    }

    private function previous(array $checks): ?array
    {
        $files = collect(Storage::files(self::DIRECTORY))->filter(fn ($f) => str_ends_with($f, '.json'))->sortDesc();
        foreach ($files as $file) {
            $data = json_decode((string) Storage::get($file), true);
            if (is_array($data) && ($data['checks'] ?? null) === $checks) {
                return $data;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string} */
    private function save(array $report): array
    {
        $name = self::DIRECTORY.'/'.now()->format('Ymd-His').'-'.(count($report['checks']) === count(SiteChecker::CHECKS) ? 'audit' : implode('-', $report['checks']));
        Storage::put($name.'.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        Storage::put($name.'.md', self::markdown($report));

        // Keep the newest reports only (each run writes two files).
        $old = collect(Storage::files(self::DIRECTORY))->sortDesc()->slice(self::KEEP * 2);
        if ($old->isNotEmpty()) {
            Storage::delete($old->all());
        }

        return [$name.'.json', $name.'.md'];
    }

    private function summary(array $report): void
    {
        $t = $report['totals'];
        $this->info(sprintf('SEO checks (%s): %d error(s), %d warning(s), %d note(s); %d page(s) rendered in %.1f s.',
            implode(', ', $report['checks']), $t['error'], $t['warn'], $t['info'], $report['stats']['pages_rendered'], $report['duration_seconds']));
        if ($report['comparison']) {
            $c = $report['comparison'];
            $this->line(sprintf('Since %s: %d new (%d error), %d resolved.', $c['previous_report'], $c['new'], $c['new_errors'], $c['resolved']));
        }
        $rows = array_map(fn ($f) => [$f['severity'], $f['check'], mb_strimwidth($f['url'], 0, 60, '…'), mb_strimwidth($f['message'], 0, 90, '…')],
            array_slice($report['findings'], 0, 25));
        if ($rows !== []) {
            $this->table(['Severity', 'Check', 'Address', 'Finding'], $rows);
            if (count($report['findings']) > 25) {
                $this->line('… '.(count($report['findings']) - 25).' more in the report.');
            }
        }
    }

    public static function markdown(array $report): string
    {
        $t = $report['totals'];
        $s = $report['stats'];
        $out = ['# SEO report, '.$report['generated_at'], '',
            'Site: '.$report['site'].'. Checks: '.implode(', ', $report['checks']).'. Limit: '.$report['limit'].'. Took '.$report['duration_seconds'].' s.', '',
            'Pages are rendered inside the application; nothing outside it was fetched. Findings are measurements of this site at this time, not a ranking forecast.', '',
            '| Errors | Warnings | Notes | Pages rendered | Sitemap addresses | News sitemap | Internal link targets | Outside links (not fetched) |',
            '|---|---|---|---|---|---|---|---|',
            sprintf('| %d | %d | %d | %d | %d | %d | %d | %d |', $t['error'], $t['warn'], $t['info'], $s['pages_rendered'], $s['sitemap_urls'], $s['news_urls'], $s['internal_links'], $s['outside_links']), ''];
        if ($c = $report['comparison'] ?? null) {
            $out[] = sprintf('Compared with %s: %d new finding(s) (%d error), %d resolved.', $c['previous_report'], $c['new'], $c['new_errors'], $c['resolved']);
            $out[] = '';
        }
        foreach (['error' => 'Errors', 'warn' => 'Warnings', 'info' => 'Notes'] as $level => $heading) {
            $rows = array_filter($report['findings'], fn ($f) => $f['severity'] === $level);
            if ($rows === []) {
                continue;
            }
            $out[] = '## '.$heading.' ('.count($rows).')';
            $out[] = '';
            $out[] = '| Check | Address | Finding |';
            $out[] = '|---|---|---|';
            foreach ($rows as $f) {
                $out[] = '| '.$f['check'].' | '.self::cell($f['url']).' | '.self::cell($f['message']).' |';
            }
            $out[] = '';
        }
        if ($report['findings'] === []) {
            $out[] = 'No findings.';
        }

        return implode("\n", $out)."\n";
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n", "\r"], ['\\|', ' ', ' '], $text);
    }
}
