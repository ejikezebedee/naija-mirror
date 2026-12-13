<?php

namespace App\Support;

use App\Models\Article;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Storage for pages kept ready-made for readers who are not signed in (App\Http\Middleware\CacheAnonymousPages).
 *
 * The store is config site.page_cache_store (PAGE_CACHE_STORE), the default cache store when unset. In production
 * the default store is the Redis that also holds sessions, queues and the newsroom publish lock, under "noeviction",
 * so the page cache can never be allowed to fill it: every copy expires after site.page_cache_ttl seconds, a copy
 * larger than site.page_cache_max_kb (compressed) is not kept, and at most site.page_cache_max_per_minute copies are
 * stored per minute. With the defaults (60 s, 64 KB, 400 a minute) the page cache can never hold more than about
 * 2 x 400 x 64 KB = 51 MB, and in practice a few MB (a compressed front page is about 11 KB).
 */
final class PageCache
{
    public static function store(): Repository
    {
        $store = config('site.page_cache_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    public static function ttl(): int
    {
        return max(1, (int) config('site.page_cache_ttl', 60));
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
        $ids = [];
        foreach ($articles as $article) {
            $ids[] = $article instanceof Article ? $article->id : (int) $article;
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return;
        }
        DB::afterCommit(function () use ($ids): void {
            foreach (Article::query()->whereKey($ids)->pluck('slug') as $slug) {
                self::store()->put('page:story:'.$slug, bin2hex(random_bytes(6)), 2 * self::ttl());
            }
        });
    }

    /** Whether one more copy may be stored this minute (site.page_cache_max_per_minute). */
    public static function allowStore(): bool
    {
        $bucket = 'page:stored:'.intdiv(time(), 60);
        $store = self::store();
        $store->add($bucket, 0, 120);

        return (int) $store->increment($bucket) <= max(1, (int) config('site.page_cache_max_per_minute', 400));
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
