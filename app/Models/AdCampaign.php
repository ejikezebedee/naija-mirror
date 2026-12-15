<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An advertising campaign: when, where (placements and contextual targeting), how much (caps, budget, rate).
 *
 * @property int $id
 * @property int $advertiser_id
 * @property string $name
 * @property string $status
 * @property string $source
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property list<string>|null $placements
 * @property list<int>|null $section_ids
 * @property list<int>|null $tag_ids
 * @property int|null $impression_cap
 * @property int|null $daily_cap
 * @property int|null $frequency_cap
 * @property int $weight
 * @property string $pricing
 * @property int $rate_kobo
 * @property int|null $budget_kobo
 * @property string|null $notes
 * @property string|null $advertiser_notes
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $rejection_reason
 * @property int|null $paused_by
 * @property Carbon $created_at
 * @property-read Advertiser $advertiser
 * @property-read User|null $approver
 */
class AdCampaign extends Model
{
    public const STATUSES = [
        'draft' => 'Draft', 'pending' => 'Waiting for approval', 'approved' => 'Approved', 'paused' => 'Paused',
        'rejected' => 'Rejected', 'ended' => 'Ended',
    ];

    public const PRICING = ['cpm' => 'Per 1,000 impressions (CPM)', 'cpc' => 'Per click (CPC)', 'flat' => 'Flat fee for the period'];

    protected $fillable = ['advertiser_id', 'name', 'starts_at', 'ends_at', 'placements', 'section_ids', 'tag_ids', 'impression_cap',
        'daily_cap', 'frequency_cap', 'weight', 'pricing', 'rate_kobo', 'budget_kobo', 'notes', 'advertiser_notes', 'created_by'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'approved_at' => 'datetime', 'placements' => 'array',
            'section_ids' => 'array', 'tag_ids' => 'array', 'impression_cap' => 'integer', 'daily_cap' => 'integer',
            'frequency_cap' => 'integer', 'weight' => 'integer', 'rate_kobo' => 'integer', 'budget_kobo' => 'integer'];
    }

    /** @return BelongsTo<Advertiser, $this> */
    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(Advertiser::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return HasMany<AdCreative, $this> */
    public function creatives(): HasMany
    {
        return $this->hasMany(AdCreative::class, 'campaign_id');
    }

    /** Approved and inside its dates: may be shown (caps are checked when serving). */
    public function scopeRunning(Builder $query): void
    {
        $query->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function isRunning(): bool
    {
        return $this->status === 'approved' && ($this->starts_at === null || $this->starts_at->lte(now()))
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /**
     * What the campaign has earned so far, in kobo, from delivered impressions/clicks (flat = the rate). Never more
     * than the budget: serving stops at the budget, but counts arriving in the last moments (the advert was already
     * on a page) are delivered free, not billed.
     */
    public function earnedKobo(int $impressions, int $clicks): int
    {
        $earned = match ($this->pricing) {
            'cpm' => intdiv($impressions * $this->rate_kobo, 1000),
            'cpc' => $clicks * $this->rate_kobo,
            default => $this->rate_kobo,
        };

        return $this->budget_kobo !== null && $this->pricing !== 'flat' ? min($earned, $this->budget_kobo) : $earned;
    }

    /** Booked by the advertiser in the portal (its price is set by staff before approval). */
    public function fromPortal(): bool
    {
        return $this->source === 'portal';
    }

    public function statusLabel(): string
    {
        if ($this->status === 'approved' && $this->ends_at !== null && $this->ends_at->isPast()) {
            return 'Ended';
        }
        if ($this->status === 'approved' && $this->starts_at !== null && $this->starts_at->isFuture()) {
            return 'Scheduled';
        }

        return $this->status === 'approved' ? 'Running' : (self::STATUSES[$this->status] ?? $this->status);
    }
}
