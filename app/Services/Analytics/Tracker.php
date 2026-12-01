<?php

namespace App\Services\Analytics;

use App\Models\Article;
use App\Services\Ads\AdServer;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * First-party reader analytics, recorded from the small script on public pages (assets/site.js).
 *
 * Privacy: no cookies, nothing stored on the reader's device, no IP address or user-agent stored.
 * To count a person once per day, the server keeps a short hash of (random salt of the day, IP, browser).
 * The salt is held only in the cache and expires after two days, and the hashes are deleted after two days,
 * so afterwards a hash cannot be traced back and visits on different days cannot be linked. Everything kept long-term is a daily total.
 */
class Tracker
{
    public const KINDS = ['view', 'read', 'link', 'outbound', 'share', 'play', 'signup', 'ad'];

    public const NETWORKS = ['whatsapp', 'facebook', 'x', 'linkedin', 'telegram', 'email', 'copy', 'native'];

    /** Public pages that are counted (by route name; every politics.* page is counted too). */
    private const PAGES = ['home', 'politics', 'politics.topic', 'section', 'podcast', 'tag', 'author', 'search', 'article',
        'about', 'policy', 'privacy', 'contact', 'corrections', 'cookies'];

    /** New values per kind and day beyond this are counted as "Other", so forged requests cannot grow the tables. */
    public const MAX_VALUES_PER_DAY = 300;


    public function __construct(private readonly BotDetector $bots, private readonly GeoIp $geo) {}

    /** @param array<string, mixed> $data the beacon payload: t (kind), p (page path) and kind-specific fields */
    public function record(Request $request, array $data): void
    {
        $kind = is_string($data['t'] ?? null) ? $data['t'] : '';
        if (! in_array($kind, self::KINDS, true)) {
            return;
        }
        $day = now()->toDateString();
        $ua = mb_substr((string) $request->userAgent(), 0, 500);

        if ($this->bots->isBot($ua)) {
            if ($kind === 'view') {
                $this->bump('analytics_site_daily', ['day' => $day], [], ['bot_views' => 1]);
            }

            return;
        }

        $page = $this->resolve(is_string($data['p'] ?? null) ? $data['p'] : '');
        if ($page === null) {
            return;
        }
        [$path, $articleId] = $page;
        $visitor = $this->visitor($request, $day, $ua);

        match ($kind) {
            'view' => $this->view($request, $data, $day, $visitor, $ua, $path, $articleId),
            'read' => $this->read($day, $visitor, $path, $articleId),
            'link' => $this->link($data, $day),
            'outbound' => $this->outbound($request, $data, $day, $articleId),
            'share' => $this->share($data, $day, $articleId),
            'play' => $this->play($day, $visitor, $path, $articleId),
            'signup' => $this->event($day, $articleId ?? 0, 'signup', 'newsletter', ''),
            'ad' => $this->adView($request, $data, $day, $visitor),
        };
    }

    private function view(Request $request, array $data, string $day, string $visitor, string $ua, string $path, ?int $articleId): void
    {
        $newVisitor = $this->mark($day, 'v|'.$visitor);
        $newOnPage = $this->mark($day, 'p|'.$visitor.'|'.$path);

        $this->bump('analytics_site_daily', ['day' => $day], [], ['views' => 1, 'visitors' => (int) $newVisitor]);
        $this->bump('analytics_pages_daily', ['day' => $day, 'path_hash' => sha1($path)], ['path' => $path, 'article_id' => $articleId],
            ['views' => 1, 'visitors' => (int) $newOnPage]);

        $source = TrafficSource::classify(
            is_string($data['r'] ?? null) ? mb_substr($data['r'], 0, 1000) : null,
            is_string($data['u'] ?? null) ? $data['u'] : null,
            (string) parse_url((string) config('app.url'), PHP_URL_HOST),
        );
        if ($source !== null) {
            $this->dimension($day, 0, 'source', $source);
            if ($articleId) {
                $this->dimension($day, $articleId, 'source', $source);
            }
        }

        if ($newVisitor || ($articleId && $newOnPage)) {
            $country = $this->geo->country($request->ip()) ?? 'Unknown';
            $device = UserAgentInfo::device($ua);
            if ($newVisitor) {
                $this->dimension($day, 0, 'device', $device);
                $this->dimension($day, 0, 'browser', UserAgentInfo::browser($ua));
                $this->dimension($day, 0, 'os', UserAgentInfo::os($ua));
                $this->dimension($day, 0, 'country', $country);
            }
            if ($articleId && $newOnPage) {
                $this->dimension($day, $articleId, 'device', $device);
                $this->dimension($day, $articleId, 'country', $country);
            }
        }

        DB::table('analytics_live')->upsert(
            [['visitor' => $visitor, 'path' => $path, 'article_id' => $articleId, 'seen_at' => now()]],
            ['visitor'], ['path', 'article_id', 'seen_at'],
        );
    }

    /** A reader reached the end of a story (counted once per reader, story and day). */
    private function read(string $day, string $visitor, string $path, ?int $articleId): void
    {
        if ($articleId === null || ! $this->mark($day, 'r|'.$visitor.'|'.$path)) {
            return;
        }
        $this->bump('analytics_pages_daily', ['day' => $day, 'path_hash' => sha1($path)], ['path' => $path, 'article_id' => $articleId], ['completions' => 1]);
        $this->bump('analytics_site_daily', ['day' => $day], [], ['completions' => 1]);
    }

    /**
     * An advert was on screen (at least half of it, for a second). The signed token proves the page showed
     * this creative in this slot; the impression and the reader's daily view count (frequency cap) go up.
     */
    private function adView(Request $request, array $data, string $day, string $visitor): void
    {
        $creativeId = is_numeric($data['c'] ?? null) ? (int) $data['c'] : 0;
        $slot = is_string($data['s'] ?? null) ? $data['s'] : '';
        $token = is_string($data['k'] ?? null) ? $data['k'] : '';
        if ($creativeId < 1 || ! array_key_exists($slot, \App\Models\AdCreative::SLOT_SIZES) || ! AdServer::validToken($creativeId, $slot, $token)) {
            return;
        }
        // Only while the campaign runs; and a reader's views beyond a daily ceiling are not billed.
        $campaignId = AdServer::runningCampaignOf($creativeId);
        if ($campaignId === null) {
            return;
        }
        // Count first, then read back (so concurrent requests cannot both slip under a limit).
        $address = VisitorId::forAddress($request, $day);
        $views = [];
        foreach (['browser' => $visitor, 'address' => $address] as $kind => $key) {
            $this->bump('ad_frequency', ['day' => $day, 'visitor' => $key, 'campaign_id' => $campaignId], [], ['views' => 1]);
            $views[$kind] = (int) DB::table('ad_frequency')->where(['day' => $day, 'visitor' => $key, 'campaign_id' => $campaignId])->value('views');
        }
        if ($views['browser'] <= AdServer::MAX_COUNTED_VIEWS && $views['address'] <= AdServer::MAX_COUNTED_VIEWS_PER_ADDRESS) {
            $this->bump('ad_stats_daily', ['day' => $day, 'creative_id' => $creativeId, 'slot' => $slot], ['campaign_id' => $campaignId], ['impressions' => 1]);
        }
    }

    /** A click on a link to another page of this site: which part of the page (label) and where to. */
    private function link(array $data, string $day): void
    {
        $target = $this->resolve(is_string($data['h'] ?? null) ? $data['h'] : '');
        if ($target === null) {
            return;
        }
        $this->event($day, 0, 'link', $this->label($data['l'] ?? null), $target[0]);
    }

    /** A click on a link to another website: only the site's host name is kept. */
    private function outbound(Request $request, array $data, string $day, ?int $articleId): void
    {
        $href = is_string($data['h'] ?? null) ? $data['h'] : '';
        $host = strtolower((string) parse_url($href, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));
        if ($host === '' || ! in_array($scheme, ['http', 'https'], true) || $host === strtolower($request->getHost())
            || ! preg_match('/^[a-z0-9.-]{1,120}$/', $host)) {
            return;
        }
        $this->event($day, $articleId ?? 0, 'outbound', '', preg_replace('/^www\./', '', $host));
    }

    private function share(array $data, string $day, ?int $articleId): void
    {
        $network = is_string($data['l'] ?? null) ? $data['l'] : '';
        if ($articleId === null || ! in_array($network, self::NETWORKS, true)) {
            return;
        }
        $this->event($day, $articleId, 'share', $network, '');
    }

    /** A podcast episode was played (counted once per listener, episode and day). */
    private function play(string $day, string $visitor, string $path, ?int $articleId): void
    {
        if ($articleId !== null && $this->mark($day, 'a|'.$visitor.'|'.$path)) {
            $this->event($day, $articleId, 'play', 'podcast', '');
        }
    }

    private function event(string $day, int $articleId, string $kind, string $label, string $target): void
    {
        $exists = DB::table('analytics_events_daily')->where(['day' => $day, 'article_id' => $articleId, 'kind' => $kind, 'label' => $label, 'target_hash' => sha1($target)])->exists();
        if (! $exists && DB::table('analytics_events_daily')->where('day', $day)->where('kind', $kind)->count() >= self::MAX_VALUES_PER_DAY) {
            [$label, $target] = [$label === '' ? '' : 'Other', 'Other'];
        }
        $this->bump('analytics_events_daily',
            ['day' => $day, 'article_id' => $articleId, 'kind' => $kind, 'label' => $label, 'target_hash' => sha1($target)],
            ['target' => $target], ['hits' => 1]);
    }

    private function dimension(string $day, int $articleId, string $kind, string $value): void
    {
        $keys = ['day' => $day, 'article_id' => $articleId, 'kind' => $kind, 'value' => mb_substr($value, 0, 120)];
        if (! DB::table('analytics_dimensions_daily')->where($keys)->exists()
            && DB::table('analytics_dimensions_daily')->where('day', $day)->where('kind', $kind)->where('article_id', $articleId)->count() >= self::MAX_VALUES_PER_DAY) {
            $keys['value'] = 'Other';
        }
        $this->bump('analytics_dimensions_daily', $keys, [], ['hits' => 1]);
    }

    /** Area of the page a link was in ("Top stories", "Menu" …), as set by data-area in the templates. */
    private function label(mixed $value): string
    {
        $label = is_string($value) ? trim($value) : '';

        return preg_match("/^[\\p{L}0-9 &':,-]{1,60}$/u", $label) ? $label : 'Page';
    }

    /**
     * A same-site path of a counted public page, normalised, with the article id for a published story.
     *
     * @return array{0: string, 1: int|null}|null
     */
    public function resolve(string $value): ?array
    {
        if ($value === '' || strlen($value) > 2000) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false) {
            return null;
        }
        if (isset($parts['host']) && strtolower($parts['host']) !== strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST))) {
            return null;
        }
        $path = '/'.trim($parts['path'] ?? '/', '/');
        if (strlen($path) > 255 || ! preg_match('#^/[A-Za-z0-9._~/-]*$#', $path)) {
            return null;
        }

        try {
            // Built on the site's own address: in production only that host is trusted, and a request for
            // "localhost" would be refused (SuspiciousOperationException, which Laravel does not log).
            $route = Route::getRoutes()->match(Request::create(rtrim((string) config('app.url'), '/').$path, 'GET'));
        } catch (HttpExceptionInterface|SuspiciousOperationException) {
            return null;
        }
        $name = (string) $route->getName();
        if (! in_array($name, self::PAGES, true) && ! str_starts_with($name, 'politics.') && ! str_starts_with($name, 'accountability')) {
            return null;
        }
        if ($name !== 'article') {
            return $this->pageExists($name, $route->parameters()) ? [$this->pagePath($path, $route), null] : null;
        }
        $id = Article::query()->visible()->where('slug', (string) $route->parameter('slug'))->value('id');

        return $id ? [$path, (int) $id] : null;
    }

    /** Pages with an address part (a section, topic, writer ...) count only when that thing exists. */
    private function pageExists(string $name, array $parameters): bool
    {
        $slug = (string) (reset($parameters) ?: '');

        return match ($name) {
            'section', 'politics.topic' => DB::table('categories')->where('slug', $slug)->exists(),
            'tag' => DB::table('tags')->where('slug', $slug)->exists(),
            'author' => DB::table('users')->where('slug', $slug)->exists(),
            default => true,
        };
    }

    /** Political database pages with an address part are grouped by page type, e.g. /politics/data/parties/{slug}. */
    private function pagePath(string $path, RoutingRoute $route): string
    {
        $name = (string) $route->getName();
        if ((str_starts_with($name, 'politics.') && $name !== 'politics.topic' || str_starts_with($name, 'accountability.')) && $route->parameterNames() !== []) {
            return '/'.ltrim($route->uri(), '/');
        }

        return $path;
    }

    /**
     * The day's secret lives only in the cache, never in the database or its backups, and expires after
     * two days: afterwards nobody, including us, can link a stored code back to an address.
     */
    private function visitor(Request $request, string $day, string $ua): string
    {
        return VisitorId::for($request, $day);
    }

    /** True the first time this mark is set today. */
    private function mark(string $day, string $key): bool
    {
        return DB::table('analytics_marks')->insertOrIgnore(['day' => $day, 'mark' => sha1($key)]) > 0;
    }

    /**
     * Add to daily counters in one statement (insert, or add to the existing row).
     *
     * @param  array<string, mixed>  $keys  unique key columns
     * @param  array<string, mixed>  $extra  columns set only when the row is created
     * @param  array<string, int>  $add  counters to increase
     */
    private function bump(string $table, array $keys, array $extra, array $add): void
    {
        $update = [];
        foreach ($add as $column => $amount) {
            $update[$column] = DB::raw($column.' + '.(int) $amount);
        }
        DB::table($table)->upsert([$keys + $extra + array_map('intval', $add)], array_keys($keys), $update);
    }

    /** Delete what is only needed for one day (salts expire from the cache by themselves): uniqueness marks and old "on the site now" rows. */
    public static function prune(): void
    {
        $keepFrom = now()->subDay()->toDateString();
        DB::table('analytics_marks')->where('day', '<', $keepFrom)->delete();
        DB::table('ad_frequency')->where('day', '<', $keepFrom)->delete();
        DB::table('analytics_live')->where('seen_at', '<', now()->subHour())->delete();
    }

    /** Safe wrapper for the beacon endpoint: analytics must never break a page. */
    public function recordQuietly(Request $request, array $data): void
    {
        try {
            $this->record($request, $data);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
