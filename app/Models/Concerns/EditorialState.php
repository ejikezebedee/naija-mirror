<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Draft / verify / publish state for entities that appear on public pages.
 * A record is public only when it is published AND verified by a named staff member.
 */
trait EditorialState
{
    public const STATUSES = ['draft', 'published', 'unpublished'];

    public function initializeEditorialState(): void
    {
        $this->mergeCasts(['verified_at' => 'datetime', 'published_at' => 'datetime']);
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', 'published')->whereNotNull('verified_at');
    }

    public function isLive(): bool
    {
        return $this->status === 'published' && $this->verified_at !== null;
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** An official URL on the record or at least one data_source row. */
    public function hasProvenance(): bool
    {
        return filled($this->official_url) || $this->sources()->exists();
    }

    public function clearVerification(): void
    {
        $this->verified_at = null;
        $this->verified_by = null;
    }
}
