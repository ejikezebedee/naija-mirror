<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One newsletter issue: subject, introduction, chosen stories and an optional sponsor slot.
 *
 * @property int $id
 * @property string $subject
 * @property string|null $preheader
 * @property string|null $intro
 * @property list<int>|null $article_ids
 * @property string|null $sponsor_name
 * @property string|null $sponsor_text
 * @property string|null $sponsor_url
 * @property string $status
 * @property int $recipients
 * @property int $sent_count
 * @property int $failed_count
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property int|null $created_by
 * @property int|null $last_edited_by
 * @property int|null $sent_by
 * @property Carbon $created_at
 * @property-read User|null $sender
 */
class NewsletterCampaign extends Model
{
    public const STATUSES = ['draft' => 'Draft', 'sending' => 'Sending', 'sent' => 'Sent', 'cancelled' => 'Cancelled'];

    public const MAX_STORIES = 10;

    /** Emails handed to the mail server per minute (gentle on a self-hosted server's reputation). */
    public const PER_MINUTE = 30;

    protected $fillable = ['subject', 'preheader', 'intro', 'article_ids', 'sponsor_name', 'sponsor_text', 'sponsor_url', 'created_by'];

    protected function casts(): array
    {
        return ['article_ids' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return HasMany<NewsletterDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(NewsletterDelivery::class, 'campaign_id');
    }

    /** The chosen stories that are public, in the chosen order. @return Collection<int, Article> */
    public function stories(): Collection
    {
        $ids = array_map('intval', $this->article_ids ?? []);
        if ($ids === []) {
            return new Collection;
        }
        $found = Article::query()->visible()->whereKey($ids)->with(['category', 'author'])->get()->keyBy('id');

        return new Collection(array_values(array_filter(array_map(fn ($id) => $found->get($id), $ids))));
    }

    public function hasSponsor(): bool
    {
        return filled($this->sponsor_name) && filled($this->sponsor_text);
    }

    /** Add ?utm_source=newsletter so visits from the issue show as "Newsletter" in reader analytics. */
    public static function tracked(string $url): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'utm_source=newsletter';
    }
}
