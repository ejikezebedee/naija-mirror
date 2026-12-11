<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ban on commenting, by the keyed code of an email address or of a network address.
 *
 * @property int $id
 * @property string $type
 * @property string $value_hash
 * @property string|null $reason
 * @property int|null $comment_id
 * @property int|null $banned_by
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class CommentBan extends Model
{
    public const TYPES = ['email' => 'Email address', 'ip' => 'Network address', 'network' => 'Wider network (IPv6 /48)'];

    protected $fillable = ['type', 'value_hash', 'reason', 'comment_id', 'banned_by', 'expires_at'];

    protected $hidden = ['value_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /** @param Builder<CommentBan> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    public function bannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'banned_by');
    }
}
