<?php

namespace App\Services\Seo;

use App\Console\Commands\SeoAuditCommand;
use Illuminate\Support\Facades\Storage;

/**
 * The stored seo:audit reports (SeoAuditCommand writes them to the local disk). Read only: listing, loading one report
 * by its name and filtering its findings. A report name is checked against the pattern the command writes, so a
 * request can never name any other file.
 */
class SeoReports
{
    /** e.g. 20261214-051000-audit or 20261214-051000-pages-links */
    public const NAME = '/^\d{8}-\d{6}-[a-z]+(?:-[a-z]+)*$/';

    /**
     * Newest first, with the summary fields only.
     *
     * @return list<array{name: string, generated_at: string, checks: list<string>, totals: array<string, int>, comparison: ?array, stats: array<string, int>, duration_seconds: float|int}>
     */
    public function list(int $max = 60): array
    {
        $names = collect(Storage::files(SeoAuditCommand::DIRECTORY))
            ->filter(fn (string $f) => str_ends_with($f, '.json'))
            ->map(fn (string $f) => basename($f, '.json'))
            ->filter(fn (string $n) => preg_match(self::NAME, $n) === 1)
            ->sortDesc()->take($max)->values();

        $out = [];
        foreach ($names as $name) {
            $report = $this->load($name);
            if ($report === null) {
                continue;
            }
            $out[] = ['name' => $name] + array_intersect_key($report, array_flip(['generated_at', 'checks', 'totals', 'comparison', 'stats', 'duration_seconds']));
        }

        return $out;
    }

    /** One report, or null when the name is not a report name or the file is missing or unreadable. */
    public function load(string $name): ?array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $path = SeoAuditCommand::DIRECTORY.'/'.$name.'.json';
        if (! Storage::exists($path)) {
            return null;
        }
        $data = json_decode((string) Storage::get($path), true);
        if (! is_array($data) || ($data['schema'] ?? null) !== 'naija-mirror-seo-report/1' || ! is_array($data['findings'] ?? null)) {
            return null;
        }

        return $data;
    }

    public function markdown(string $name): ?string
    {
        return $this->load($name) === null ? null : Storage::get(SeoAuditCommand::DIRECTORY.'/'.$name.'.md');
    }

    /**
     * @param  array{severity?: ?string, check?: ?string, q?: ?string}  $filters
     * @return list<array<string, string>>
     */
    public function filter(array $report, array $filters): array
    {
        $severity = $filters['severity'] ?? null;
        $check = $filters['check'] ?? null;
        $q = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        return array_values(array_filter($report['findings'], function (array $f) use ($severity, $check, $q) {
            return ($severity === null || $severity === '' || $f['severity'] === $severity)
                && ($check === null || $check === '' || $f['check'] === $check)
                && ($q === '' || str_contains(mb_strtolower($f['url'].' '.$f['message'].' '.$f['code']), $q));
        }));
    }
}
