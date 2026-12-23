<?php

namespace App\Support;

use App\Services\ContentCache;

/**
 * Whether the menus link to the podcast page. Without a published episode that page only says "No episodes yet" (and is
 * noindex), so "Listen" in the header and "Podcast" in the header's second row, the footer and "All sections" appear with
 * the first one.
 */
final class PodcastMenu
{
    /**
     * Kept with ContentCache: no query per page, and publishing or unpublishing an episode starts a new version, so the
     * links come and go at once (an episode scheduled for later: within a few minutes of its time).
     */
    public static function open(): bool
    {
        return app(ContentCache::class)->remember('podcast-has-episodes', fn () => Podcast::episodes()->exists(), 60, 300);
    }

    /**
     * The navigation (App\Support\Navigation) without its podcast links while there is no episode.
     *
     * @param  list<array{key: string, label: string, url: string, sub: list<array{label: string, url: string}>, roots: list<string>}>  $rows
     * @return list<array{key: string, label: string, url: string, sub: list<array{label: string, url: string}>, roots: list<string>}>
     */
    public static function rows(array $rows): array
    {
        if (self::open()) {
            return $rows;
        }
        $hub = route('podcast');

        return array_map(function (array $row) use ($hub): array {
            $row['sub'] = array_values(array_filter($row['sub'], fn (array $item) => $item['url'] !== $hub));

            return $row;
        }, $rows);
    }
}
