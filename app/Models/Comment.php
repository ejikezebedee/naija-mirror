<?php

namespace App\Models;

use App\Services\ContentCache;
use App\Support\CommentText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A reader's comment on an article. Only keyed one-way codes of the commenter's email and network
 * address are stored (never the addresses), and they are never shown, not even to moderators.
 *
 * @property int $id
 * @property int $article_id
 * @property int|null $parent_id
 * @property string $display_name
 * @property string $body
 * @property string $status
 * @property string|null $held_reason
 * @property int $report_count
 * @property string|null $email_hash
 * @property string|null $ip_hash
 * @property string|null $net_hash
 * @property string|null $body_hash
 * @property \Illuminate\Support\Carbon|null $moderated_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class Comment extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Reasons a comment waits for a moderator, as shown in the newsroom. */
    public const HOLD_REASONS = [
        'first_comment' => 'First comment from this email address',
        'links' => 'Contains several links',
        'review_words' => 'Contains words on the review list',
        'personal_data' => 'Looks like it contains an email address or phone number',
        'duplicate' => 'Same text was recently posted by someone else',
        'no_pow' => 'Browser check not completed (JavaScript off, or automated)',
        'busy_network' => 'Many comments from the same network address this hour (often a shared mobile address)',
        'turnstile' => 'Turnstile check not passed',
        'reported' => 'Hidden after readers reported it',
        'manual' => 'Sent back to the queue by a moderator',
    ];

    /**
     * Story pages are kept ready-made for readers who are not signed in (App\Http\Middleware\CacheAnonymousPages). A
     * change to what readers see (a published comment, any change of status, an edit, a deletion) bumps the content
     * version, so a comment a moderator hides or deletes disappears at once. Bulk updates that skip these events
     * bump it themselves (CommentModerationController::ban).
     */
    protected static function booted(): void
    {
        static::saved(function (Comment $comment): void {
            $visible = $comment->wasRecentlyCreated
                ? $comment->status === self::APPROVED
                : $comment->wasChanged(['status', 'body', 'display_name', 'parent_id']);
            if ($visible) {
                self::bumpAfterCommit();
            }
        });
        static::deleted(fn () => self::bumpAfterCommit());
    }

    /** After the transaction commits (at once outside one), so no reader can rebuild the page from the old rows. */
    private static function bumpAfterCommit(): void
    {
        DB::afterCommit(fn () => app(ContentCache::class)->bump());
    }

    protected $fillable = [
        'article_id', 'parent_id', 'display_name', 'body', 'status', 'held_reason', 'report_count', 'fingerprint',
        'email_hash', 'ip_hash', 'net_hash', 'body_hash', 'moderated_by', 'moderated_at',
    ];

    protected $hidden = ['fingerprint', 'email_hash', 'ip_hash', 'net_hash', 'body_hash'];

    protected function casts(): array
    {
        return ['moderated_at' => 'datetime', 'report_count' => 'integer'];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(CommentReport::class);
    }

    /** @param Builder<Comment> $query */
    public function scopeApproved(Builder $query): void
    {
        $query->where('status', self::APPROVED);
    }

    /** Escaped body with plain web addresses turned into safe links. */
    public function bodyHtml(): string
    {
        return CommentText::toHtml($this->body);
    }

    /** @return list<string> human-readable hold reasons */
    public function holdReasons(): array
    {
        return array_values(array_map(
            fn (string $key) => self::HOLD_REASONS[$key] ?? $key,
            array_filter(explode(',', (string) $this->held_reason)),
        ));
    }
}
