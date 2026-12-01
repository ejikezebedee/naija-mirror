<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * A formal complaint about published content, with a decision and at most one appeal decided by someone else.
 *
 * @property int $id
 * @property string $reference
 * @property string $type
 * @property int|null $article_id
 * @property string|null $article_url
 * @property string $description
 * @property string|null $outcome_sought
 * @property string|null $name
 * @property string|null $email
 * @property string $status
 * @property string|null $decision
 * @property int|null $correction_id
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $appeal_text
 * @property Carbon|null $appealed_at
 * @property string|null $appeal_status
 * @property string|null $appeal_decision
 * @property int|null $appeal_decided_by
 * @property Carbon|null $appeal_decided_at
 * @property string|null $internal_note
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property-read Article|null $article
 * @property-read Correction|null $correction
 * @property-read User|null $decider
 * @property-read User|null $appealDecider
 */
class Complaint extends Model
{
    public const TYPES = [
        'accuracy' => 'Accuracy (something is wrong)', 'fairness' => 'Fairness or right of reply', 'privacy' => 'Privacy',
        'harassment' => 'Harassment or discrimination', 'copyright' => 'Copyright', 'moderation' => 'A moderation decision (for example a removed comment)',
        'other' => 'Other editorial standards matter',
    ];

    public const STATUSES = [
        'received' => 'Received', 'investigating' => 'Being investigated', 'upheld' => 'Upheld', 'partly_upheld' => 'Partly upheld',
        'not_upheld' => 'Not upheld', 'withdrawn' => 'Withdrawn',
    ];

    public const DECISIONS = ['upheld', 'partly_upheld', 'not_upheld'];

    public const APPEAL_STATUSES = ['pending' => 'Appeal pending', 'allowed' => 'Appeal allowed', 'dismissed' => 'Appeal dismissed'];

    /** Target time to decide, and the window to appeal a decision. */
    public const RESPONSE_DAYS = 14;

    public const APPEAL_DAYS = 28;

    /** Name and email are removed this long after closure. */
    public const RETENTION_DAYS = 730;

    protected $fillable = ['reference', 'type', 'article_id', 'article_url', 'description', 'outcome_sought', 'name', 'email', 'fingerprint'];

    protected $hidden = ['name', 'email', 'fingerprint'];

    protected function casts(): array
    {
        return ['name' => 'encrypted', 'email' => 'encrypted', 'decided_at' => 'datetime', 'appealed_at' => 'datetime',
            'appeal_decided_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    /** @return BelongsTo<Correction, $this> */
    public function correction(): BelongsTo
    {
        return $this->belongsTo(Correction::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function appealDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'appeal_decided_by');
    }

    public function isDecided(): bool
    {
        return in_array($this->status, self::DECISIONS, true);
    }

    public function canBeAppealed(): bool
    {
        return $this->isDecided() && $this->appealed_at === null && $this->decided_at !== null
            && $this->decided_at->copy()->addDays(self::APPEAL_DAYS)->isFuture();
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, ['received', 'investigating'], true) && $this->created_at->copy()->addDays(self::RESPONSE_DAYS)->isPast();
    }

    /** Signed, expiring link for the complainant's appeal (sent in the decision email). */
    public function appealUrl(): string
    {
        return URL::temporarySignedRoute('complaints.appeal', ($this->decided_at ?? now())->copy()->addDays(self::APPEAL_DAYS), ['complaint' => $this->reference]);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** Remove complainants' name and email two years after closure; the complaint itself stays for the record. */
    public static function prune(): int
    {
        return static::query()->whereNotNull('closed_at')->where('closed_at', '<', now()->subDays(self::RETENTION_DAYS))
            ->where(fn ($q) => $q->whereNotNull('name')->orWhereNotNull('email'))->update(['name' => null, 'email' => null, 'fingerprint' => null]);
    }
}
