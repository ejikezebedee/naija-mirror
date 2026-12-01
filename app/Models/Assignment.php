<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A piece of newsroom work given to one person, with a deadline (Master plan modules 03 and 08).
 *
 * @property int $id
 * @property string $title
 * @property string|null $brief
 * @property string $type
 * @property string $status
 * @property string $priority
 * @property int|null $desk_id
 * @property int|null $assignee_id
 * @property int|null $assigned_by
 * @property int|null $article_id
 * @property Carbon|null $due_at
 * @property Carbon|null $completed_at
 * @property string|null $outcome
 * @property Carbon $created_at
 * @property-read Desk|null $desk
 * @property-read User|null $assignee
 * @property-read User|null $assigner
 * @property-read Article|null $article
 */
class Assignment extends Model
{
    public const TYPES = [
        'story' => 'Story', 'follow_up' => 'Follow-up', 'photo' => 'Photos', 'video' => 'Video', 'podcast' => 'Podcast',
        'fact_check' => 'Fact check', 'legal_review' => 'Legal review', 'edit' => 'Edit / review', 'research' => 'Research',
    ];

    public const STATUSES = ['open' => 'Open', 'in_progress' => 'In progress', 'filed' => 'Filed', 'done' => 'Done', 'cancelled' => 'Cancelled'];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    /** Statuses that still need work. */
    public const ACTIVE = ['open', 'in_progress', 'filed'];

    protected $fillable = ['title', 'brief', 'type', 'status', 'priority', 'desk_id', 'assignee_id', 'assigned_by', 'article_id', 'due_at', 'completed_at', 'outcome'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /** @return BelongsTo<Desk, $this> */
    public function desk(): BelongsTo
    {
        return $this->belongsTo(Desk::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', self::ACTIVE);
    }

    public function isOverdue(): bool
    {
        return $this->due_at !== null && $this->due_at->isPast() && in_array($this->status, self::ACTIVE, true);
    }
}
