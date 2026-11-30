<?php

namespace App\Models;

use App\Enums\FactCheckRating;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property \App\Enums\FactCheckRating $rating
 * @property \Illuminate\Support\Carbon|null $claim_date
 * @property \Illuminate\Support\Carbon|null $checked_at
 */
class FactCheck extends Model
{
    protected $fillable = ['article_id', 'claim', 'claimant', 'claim_date', 'claim_url', 'rating', 'rating_explanation', 'checked_by', 'checked_at'];

    protected function casts(): array
    {
        return ['rating' => FactCheckRating::class, 'claim_date' => 'date', 'checked_at' => 'datetime'];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    public function isSignedOff(): bool
    {
        return $this->checked_at !== null && $this->checked_by !== null;
    }
}
