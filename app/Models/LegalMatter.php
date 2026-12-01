<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A legal matter in the restricted register: a defamation or takedown notice, a copyright claim, a court
 * order, a regulator's letter. Documents are referenced by link (kept in the owner's own document store).
 *
 * @property int $id
 * @property string $type
 * @property string $title
 * @property string|null $counterparty
 * @property int|null $article_id
 * @property Carbon $received_on
 * @property Carbon|null $deadline_on
 * @property string $status
 * @property string|null $summary
 * @property string|null $outcome
 * @property string|null $document_url
 * @property int|null $owner_id
 * @property Carbon|null $closed_at
 * @property-read Article|null $article
 * @property-read User|null $owner
 */
class LegalMatter extends Model
{
    public const TYPES = [
        'defamation' => 'Defamation complaint or letter', 'takedown' => 'Takedown request', 'copyright' => 'Copyright claim',
        'court' => 'Court order or proceedings', 'regulator' => 'Regulator letter', 'privacy' => 'Data-protection request', 'other' => 'Other',
    ];

    public const STATUSES = ['open' => 'Open', 'waiting' => 'Waiting for the other side', 'closed' => 'Closed'];

    protected $fillable = ['type', 'title', 'counterparty', 'article_id', 'received_on', 'deadline_on', 'status', 'summary', 'outcome', 'document_url', 'owner_id', 'created_by'];

    protected function casts(): array
    {
        return ['received_on' => 'date', 'deadline_on' => 'date', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function isOverdue(): bool
    {
        return $this->status !== 'closed' && $this->deadline_on !== null && $this->deadline_on->isPast();
    }
}
