<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Aggregate per-article, per-day reading counter (article_views: "Most read", the analytics pages). No cookies, no
 * visitor identifiers. Called when a story page is built (Public\ArticleController::show) and when the server-side
 * page cache serves a ready-made story page (CacheAnonymousPages), so caching never hides a reading.
 */
class ArticleViewCounter
{
    /** Request attribute: the story this page view counts for, read by the page cache when it stores the page. */
    public const ATTRIBUTE = 'nm.counts_article';

    public function count(int $articleId, bool $bot): void
    {
        try {
            $day = now()->toDateString();
            DB::table('article_views')->insertOrIgnore(['article_id' => $articleId, 'day' => $day, 'views' => 0, 'bot_views' => 0]);
            $update = ['views' => DB::raw('views + 1')];
            if ($bot) {
                $update['bot_views'] = DB::raw('bot_views + 1');
            }
            DB::table('article_views')->where('article_id', $articleId)->where('day', $day)->update($update);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
