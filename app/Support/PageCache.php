<?php

namespace App\Support;

use App\Models\Article;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Storage for pages kept ready-made for readers who are not signed in (App\Http\Middleware\CacheAnonymousPages).
 *
 * The store is config site.page_cache_store (PAGE_CACHE_STORE), the default cache store when unset. In production
 * the default store is the Redis that also holds sessions, queues and the newsroom publish lock, under "noeviction",
 * so the page cache can never be allowed to fill it: every copy expires after site.page_cache_ttl seconds (at most
 * 60: ttl() clamps it, because the bound below counts copies stored in the current and the previous minute), a copy
 * larger than site.page_cache_max_kb (compressed) is not kept, and each kind of page has its own budget of copies
 * stored per minute (stories, listings, and the small fixed set of front pages, so crawlers reading stories or
 * listings can never leave the front pages uncached). With the defaults (64 KB; 300 + 100 + 100 a minute) the page
 * cache can never hold more than about 2 x 500 x 64 KB = 64 MB, and in practice a few MB (a compressed front page is
 * about 11 KB). A spent budget is logged once a minute per kind.
 *
 * Every use of the store fails open: an error is reported and the page is built (or the write goes on) as usual.
 */
final class PageCache
{
    public const STORIES = 'stories';

    /**
     * Whether the request is for the site's own address (APP_URL: scheme, host, port and base path). Trusted hosts do
     * not check the port, and a request through /index.php keeps that in its base path, so any other root would make
     * links that only that request should get; such requests are built as usual and never kept.
     */
    public static function canonicalRoot(\Illuminate\Http\Request $request): bool
    {
        $scheme = $request->getScheme();
        $port = (int) $request->getPort();
        $defaultPort = $port === ($scheme === 'https' ? 443 : 80);
        $root = self::normalRoot($scheme, $request->getHost(), $defaultPort ? null : $port, $request->getBaseUrl());
        $url = parse_url((string) config('app.url'));
        $configured = is_array($url) && isset($url['scheme'], $url['host'])
            ? self::normalRoot($url['scheme'], $url['host'], $url['port'] ?? null, $url['path'] ?? '')
            : null;
        if ($root === $configured) {
            return true;
        }
        // An ordinary request (default port, no /index.php) that still differs means APP_URL does not match the public
        // address (http or https, www): the menu and page caching then stay off. Said in the log at most once an hour.
        if ($defaultPort && $request->getBaseUrl() === '') {
            try {
                if (Cache::add('page:root-mismatch-logged', 1, 3600)) {
                    Log::warning('The request address does not match APP_URL, so the menu and pages are not kept ready-made.', ['request_root' => $root, 'app_url' => $configured]);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return false;
    }

    /** scheme://host[:port]/base, lower case, without the scheme's default port or a trailing slash. */
    private static function normalRoot(string $scheme, string $host, ?int $port, string $base): string
    {
        $scheme = strtolower($scheme);
        $port = $port === null || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':'.$port;

        return $scheme.'://'.strtolower($host).$port.rtrim($base, '/');
    }

    public const LISTINGS = 'listings';

    public const FRONT = 'front';

    /** Budget per kind of page: config key and default copies stored per minute. */
    private const BUDGETS = [
        self::STORIES => ['site.page_cache_max_stories_per_minute', 300],
        self::LISTINGS => ['site.page_cache_max_listings_per_minute', 100],
        self::FRONT => ['site.page_cache_max_front_per_minute', 100],
    ];

    public static function store(): Repository
    {
        $store = config('site.page_cache_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    public static function ttl(): int
    {
        return min(60, max(1, (int) config('site.page_cache_ttl', 60)));
    }

    /**
     * A placeholder only this server can write: derived from the application key, so a reader cannot put it in a
     * comment to stop a story being cached, or to have a token put where they choose.
     */
    public static function hole(string $name): string
    {
        return '@@nm-'.substr(hash_hmac('sha256', 'page-cache-hole|'.$name, (string) config('app.key')), 0, 24).'@@';
    }

    /** The generation of one story's ready-made page; part of the key of the story page. */
    public static function storyGeneration(string $slug): string
    {
        $generation = self::store()->get('page:story:'.$slug);

        return is_string($generation) ? $generation : '0';
    }

    /**
     * Drops the ready-made page of these stories (a comment published, hidden or deleted; comments closed or reopened)
     * without touching the rest of the site. Runs once the database change commits. The new generation lives twice the
     * TTL: by the time it expires and the key falls back to "0", every copy stored under "0" has expired too.
     *
     * @param  iterable<int|Article>  $articles
     */
    public static function forgetStories(iterable $articles): void
    {
        if (! config('site.page_cache', false)) {
            return; // switched off: no story copies to drop, and no writes to the store
        }
        $ids = [];
        foreach ($articles as $article) {
            $ids[] = $article instanceof Article ? $article->id : (int) $article;
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return;
        }
        DB::afterCommit(function () use ($ids): void {
            try {
                foreach (Article::query()->whereKey($ids)->pluck('slug') as $slug) {
                    self::store()->put('page:story:'.$slug, bin2hex(random_bytes(6)), 2 * self::ttl());
                }
            } catch (Throwable $e) {
                report($e); // the comment change is committed; its story's copy then expires within the TTL
            }
        });
    }

    /** Whether one more copy of this kind of page (STORIES, LISTINGS, FRONT) may be stored this minute. */
    public static function allowStore(string $kind): bool
    {
        [$configKey, $default] = self::BUDGETS[$kind] ?? self::BUDGETS[self::LISTINGS];
        $limit = max(1, (int) config($configKey, $default));
        $bucket = 'page:stored:'.$kind.':'.intdiv(time(), 60);
        $store = self::store();
        $store->add($bucket, 0, 120);
        $used = (int) $store->increment($bucket);
        if ($used === $limit + 1) {
            Log::warning('Page cache: the store budget for '.$kind.' pages is spent for this minute; further pages are served without being kept.', ['kind' => $kind, 'limit' => $limit]);
        }

        return $used <= $limit;
    }

    /** The page compressed for storage, or null when it is larger than site.page_cache_max_kb once compressed. */
    public static function pack(string $html): ?string
    {
        $packed = gzdeflate($html, 6);
        if ($packed === false || strlen($packed) > 1024 * max(1, (int) config('site.page_cache_max_kb', 64))) {
            return null;
        }

        return $packed;
    }

    public static function unpack(string $packed): ?string
    {
        try {
            $html = gzinflate($packed);
        } catch (\ErrorException) {
            return null; // a damaged copy is rebuilt, never served
        }

        return is_string($html) ? $html : null;
    }
}
