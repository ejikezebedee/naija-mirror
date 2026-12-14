<?php

namespace App\Services\Google;

use App\Models\Integration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use RuntimeException;

/**
 * PageSpeed Insights API v5 (SEO programme, phase 12). Off until the owner saves an API key on the Integrations page;
 * the key is stored encrypted (Integration "pagespeed", APP_KEY) and sent in the X-Goog-Api-Key header, never in an
 * address, so it cannot appear in logs or error messages.
 *
 * Only this website's own https pages can be measured (Google fetches them; nothing else is ever sent). Field data is
 * what real Chrome users saw over 28 days (CrUX, 75th percentile), for the page or, when the page has too little
 * traffic, for the whole site ("origin"); lab data is one simulated load. They are stored apart and never mixed.
 */
class PageSpeedClient
{
    public const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    public const PER_MINUTE = 6;

    public static function integration(): Integration
    {
        return Integration::for('pagespeed');
    }

    public function isConfigured(): bool
    {
        return filled(self::integration()->credentials['api_key'] ?? null);
    }

    /**
     * Measure one page and store the result.
     *
     * @return array<string, mixed> the stored row
     */
    public function measure(string $url, string $strategy = 'mobile'): array
    {
        if (! in_array($strategy, ['mobile', 'desktop'], true)) {
            throw new InvalidArgumentException('Strategy must be mobile or desktop.');
        }
        $this->assertOwnPage($url);
        $key = self::integration()->credentials['api_key'] ?? null;
        if (blank($key)) {
            throw new RuntimeException('No PageSpeed API key is saved.');
        }
        if (RateLimiter::tooManyAttempts('pagespeed-api', self::PER_MINUTE)) {
            throw new RuntimeException('PageSpeed rate limit reached on this site ('.self::PER_MINUTE.' a minute); try again shortly.');
        }
        RateLimiter::hit('pagespeed-api', 60);

        $response = Http::timeout(90)->connectTimeout(10)->acceptJson()
            ->withHeaders(['X-Goog-Api-Key' => $key])
            ->get(self::ENDPOINT, ['url' => $url, 'strategy' => $strategy, 'category' => 'performance']);
        if (! $response->successful()) {
            throw new RuntimeException('PageSpeed Insights API error (HTTP '.$response->status().').');
        }
        $data = $response->json();

        $page = $data['loadingExperience'] ?? [];
        $scope = 'none';
        $field = [];
        if (! empty($page['metrics']) && empty($page['origin_fallback'])) {
            [$scope, $field] = ['page', $page];
        } elseif (! empty($data['originLoadingExperience']['metrics'])) {
            [$scope, $field] = ['origin', $data['originLoadingExperience']];
        }
        $metric = fn (string $name) => isset($field['metrics'][$name]['percentile']) ? (int) $field['metrics'][$name]['percentile'] : null;
        $audit = fn (string $name) => isset($data['lighthouseResult']['audits'][$name]['numericValue']) ? (float) $data['lighthouseResult']['audits'][$name]['numericValue'] : null;
        $score = $data['lighthouseResult']['categories']['performance']['score'] ?? null;
        $cls = $metric('CUMULATIVE_LAYOUT_SHIFT_SCORE');
        $labCls = $audit('cumulative-layout-shift');
        $labLcp = $audit('largest-contentful-paint');
        $labTbt = $audit('total-blocking-time');

        $row = [
            'url' => $url,
            'url_hash' => sha1($url),
            'strategy' => $strategy,
            'field_scope' => $scope,
            'field_lcp_ms' => $metric('LARGEST_CONTENTFUL_PAINT_MS'),
            'field_inp_ms' => $metric('INTERACTION_TO_NEXT_PAINT'),
            // CrUX reports CLS multiplied by 100.
            'field_cls' => $cls === null ? null : round($cls / 100, 3),
            'field_category' => isset($field['overall_category']) ? mb_substr((string) $field['overall_category'], 0, 20) : null,
            'lab_score' => is_numeric($score) ? (int) round($score * 100) : null,
            'lab_lcp_ms' => $labLcp === null ? null : (int) round($labLcp),
            'lab_cls' => $labCls === null ? null : round($labCls, 3),
            'lab_tbt_ms' => $labTbt === null ? null : (int) round($labTbt),
            'fetched_at' => now(),
        ];
        DB::table('pagespeed_results')->insert($row);

        return $row;
    }

    /** Only this website's own https pages, on the APP_URL host, with no credentials or port tricks. */
    public function assertOwnPage(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || strtolower($parts['host'] ?? '') !== $host || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new InvalidArgumentException('Only this website\'s own https pages can be measured.');
        }
    }
}
