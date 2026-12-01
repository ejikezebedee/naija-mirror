<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A breaking-news alert shown across the site until it expires or an editor ends it.
 *
 * @property int $id
 * @property string $headline
 * @property string $level
 * @property int|null $article_id
 * @property string|null $url
 * @property Carbon $starts_at
 * @property Carbon $expires_at
 * @property Carbon|null $ended_at
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read Article|null $article
 * @property-read User|null $creator
 */
class BreakingAlert extends Model
{
    public const LEVELS = ['breaking' => 'Breaking', 'developing' => 'Developing', 'alert' => 'Alert'];

    /** How long an alert may run, in hours (the form offers these). */
    public const DURATIONS = [1 => '1 hour', 3 => '3 hours', 6 => '6 hours', 12 => '12 hours', 24 => '24 hours'];

    public const MAX_SHOWN = 3;

    protected $fillable = ['headline', 'level', 'article_id', 'url', 'starts_at', 'expires_at', 'ended_at', 'created_by'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('ended_at')->where('starts_at', '<=', now())->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->ended_at === null && $this->starts_at->lte(now()) && $this->expires_at->isFuture();
    }

    /** Where the alert links: the story when it is public, otherwise the given address (or nowhere). */
    public function link(): ?string
    {
        if ($this->article !== null) {
            return $this->article->isVisible() ? $this->article->url() : null;
        }

        return $this->url;
    }

    /**
     * Active alerts for the public bar, as plain arrays (safe to cache).
     *
     * Each carries its expiry time so the page can drop it the moment it expires, even from a cached list.
     *
     * @return list<array{headline: string, level: string, label: string, url: ?string, expires: int}>
     */
    public static function forBar(): array
    {
        return static::query()->active()->with('article')->latest('starts_at')->limit(self::MAX_SHOWN)->get()
            ->map(fn (self $a) => ['headline' => $a->headline, 'level' => $a->level, 'label' => self::LEVELS[$a->level] ?? 'Breaking',
                'url' => $a->link(), 'expires' => $a->expires_at->getTimestamp()])
            ->all();
    }

    /** The cached bar list without anything that has expired since it was cached. */
    public static function stillShowing(array $bar): array
    {
        return array_values(array_filter($bar, fn (array $alert) => ($alert['expires'] ?? 0) > now()->getTimestamp()));
    }
}
