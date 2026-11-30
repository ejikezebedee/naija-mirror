<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ElectionResult extends Model
{
    /** @var array<string, string> status key => wording shown beside every figure */
    public const STATUSES = [
        'provisional' => 'Provisional (not final)',
        'certified' => 'Certified',
        'disputed' => 'Disputed',
        'annulled' => 'Annulled',
    ];

    protected $fillable = [
        'figure_id', 'party_id', 'candidate_name', 'constituency', 'votes', 'vote_share', 'result_status',
        'is_winner', 'declared_at', 'source_name', 'source_url', 'retrieved_at',
    ];

    protected function casts(): array
    {
        return [
            'votes' => 'integer',
            'vote_share' => 'decimal:3',
            'is_winner' => 'boolean',
            'declared_at' => 'date',
            'retrieved_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    /** Rows readers may see: a named staff member has checked them against the source. */
    public function scopeVerified(Builder $query): Builder
    {
        return $query->whereNotNull('verified_at');
    }

    public function election(): BelongsTo
    {
        return $this->belongsTo(Election::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(PoliticalParty::class, 'party_id');
    }

    public function figure(): BelongsTo
    {
        return $this->belongsTo(PoliticalFigure::class, 'figure_id');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->result_status] ?? $this->result_status;
    }
}
