<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-article discussion state (closed or open). Separate from the article so that closing a discussion
 * is a moderation decision, not an article edit.
 *
 * @property int $id
 * @property int $article_id
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property int|null $closed_by
 * @property \Illuminate\Support\Carbon|null $reopened_at
 */
class CommentThread extends Model
{
    protected $fillable = ['article_id', 'closed_at', 'closed_by', 'reopened_at'];

    /** Closing or reopening a story's comments shows at once on pages kept ready-made (CacheAnonymousPages). */
    protected static function booted(): void
    {
        static::saved(fn (CommentThread $thread) => \App\Support\PageCache::forgetStories([(int) $thread->article_id]));
        static::deleted(fn (CommentThread $thread) => \App\Support\PageCache::forgetStories([(int) $thread->article_id]));
    }

    protected function casts(): array
    {
        return ['closed_at' => 'datetime', 'reopened_at' => 'datetime'];
    }

    /**
     * Closed by a moderator, or older than the automatic closing age (comments.close_after_days) unless a moderator
     * reopened it.
     */
    public static function isClosed(Article $article): bool
    {
        $thread = static::query()->where('article_id', $article->id)->first();
        if ($thread?->closed_at !== null) {
            return true;
        }
        if ($thread?->reopened_at !== null) {
            return false;
        }
        $days = (int) config('comments.close_after_days', 0);
        $published = $article->first_published_at ?? $article->publish_at;

        return $days > 0 && $published !== null && $published->lt(now()->subDays($days));
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
