<?php

namespace App\Jobs;

use App\Models\Article;
use App\Services\Search\SearchIndex;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Brings one story's search entry up to date after the editorial workflow changed it (queued, after the change
 * is committed). One waiting job per story (a later change while it waits is covered, since the job reads the
 * story when it runs). Retried with back-off if the search service is briefly unavailable; the nightly rebuild
 * (search:rebuild) repairs anything still missed, such as renamed sections or topics.
 */
class SyncArticleSearch implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly int $articleId)
    {
        $this->afterCommit();
    }

    /** Queue a sync when a search service is configured (even before search is switched over to it). */
    public static function forArticle(int $articleId): void
    {
        if (filled(config('search.meilisearch.key'))) {
            self::dispatch($articleId);
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->articleId;
    }

    public function handle(SearchIndex $index): void
    {
        if (! $index->configured()) {
            return;
        }
        $article = Article::query()->find($this->articleId);
        $article === null ? $index->remove($this->articleId) : $index->sync($article);
    }
}
