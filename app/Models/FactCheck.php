<?php

namespace App\Models;

use App\Enums\FactCheckRating;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property \App\Enums\FactCheckRating $rating
 * @property \Illuminate\Support\Carbon|null $claim_date
 * @property \Illuminate\Support\Carbon|null $checked_at
 * @property int|null $saved_by
 * @property int|null $checked_by
 */
class FactCheck extends Model
{
    /** What a sign-off approves: the verdict as readers will see it (SEC-M2). */
    public const VERDICT_FIELDS = ['claim', 'claimant', 'claim_date', 'claim_url', 'rating', 'rating_explanation'];

    protected $fillable = ['article_id', 'claim', 'claimant', 'claim_date', 'claim_url', 'rating', 'rating_explanation', 'saved_by', 'checked_by', 'checked_at'];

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

    /** The person who last saved the verdict; they may not sign it off (SEC-M2). */
    public function saver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saved_by');
    }

    /**
     * The verdict a person is shown when they sign it off, as a hash. The sign-off form sends it back, so a verdict
     * changed after the page was opened is never approved unseen (ArticleWorkflow::signOffFactCheck).
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            $this->id, $this->claim, $this->claimant, $this->claim_date?->toDateString(), $this->claim_url,
            $this->rating->value, $this->rating_explanation, $this->saved_by,
        ]));
    }

    public function isSignedOff(): bool
    {
        return $this->checked_at !== null && $this->checked_by !== null;
    }
}
