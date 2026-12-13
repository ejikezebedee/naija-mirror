<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Versioned public-content cache. Any publish, unpublish or edit to public content
 * bumps the version, which invalidates every derived key at once (works with any
 * cache store, including those without tags). Reads use stale-while-revalidate
 * (Cache::flexible) so a cold key is recomputed by one request, not a stampede.
 */
class ContentCache
{
    private const VERSION_KEY = 'content:version';

    public function version(): int
    {
        return (int) Cache::rememberForever(self::VERSION_KEY, fn () => 1);
    }

    /**
     * Inside a database transaction the new version takes effect only once it commits (at once outside one). A reader
     * whose request falls between a bump and the commit would otherwise build the page from the old rows and keep it
     * under the new version (pages kept ready-made by CacheAnonymousPages, and every key of remember()).
     */
    public function bump(): void
    {
        DB::afterCommit(function (): void {
            try {
                if (! Cache::has(self::VERSION_KEY)) {
                    Cache::forever(self::VERSION_KEY, 1);
                }
                Cache::increment(self::VERSION_KEY);
            } catch (\Throwable $e) {
                // The write is committed: a cache error must not turn it into an error page or skip the code after it.
                // Ready-made pages then expire on their own within 60 s; values kept with remember() (the menu,
                // listings, sitemaps) can show the old content until their stale time runs out (up to an hour).
                report($e);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $key, Closure $callback, int $fresh = 60, int $stale = 300): mixed
    {
        return Cache::flexible('public:'.$this->version().':'.$key, [$fresh, $stale], $callback);
    }
}
