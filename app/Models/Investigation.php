<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A restricted investigation. Only its team (and the platform owner) may see it.
 *
 * @property int $id
 * @property string $codename
 * @property string|null $summary
 * @property string $status
 * @property int|null $lead_id
 * @property int|null $article_id
 * @property int|null $created_by
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User|null $lead
 * @property-read Article|null $article
 */
class Investigation extends Model
{
    public const STATUSES = [
        'open' => 'Open', 'active' => 'Reporting', 'legal' => 'With legal', 'ready' => 'Ready to publish', 'published' => 'Published', 'closed' => 'Closed',
    ];

    protected $fillable = ['codename', 'summary', 'status', 'lead_id', 'article_id', 'created_by'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_id');
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('added_at')->orderBy('name');
    }

    /** @return HasMany<InvestigationEvidence, $this> */
    public function evidence(): HasMany
    {
        return $this->hasMany(InvestigationEvidence::class)->latest('id');
    }

    /** @return HasMany<InvestigationNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(InvestigationNote::class)->latest('id');
    }

    /** Need to know: team members, and the platform owner. Nobody else, whatever their role. */
    public function visibleTo(User $user): bool
    {
        if (! $user->is_active || ! $user->role->isNewsroom()) {
            return false;
        }

        return $user->role === Role::Owner || $this->members()->whereKey($user->id)->exists();
    }

    /** The lead and the platform owner manage the team and the status. */
    public function managedBy(User $user): bool
    {
        return $user->is_active && ($user->role === Role::Owner || (int) $this->lead_id === (int) $user->id);
    }
}
