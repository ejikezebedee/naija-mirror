<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\HasAccountabilityUpdates;
use App\Models\Concerns\PoliticalRecord;
use App\Support\Accountability;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A public promise by an official or government, and what became of it (Promise Tracker).
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property int|null $figure_id
 * @property string|null $made_by
 * @property Carbon|null $made_on
 * @property Carbon|null $deadline_on
 * @property string $sector
 * @property string $state
 * @property string $commitment_status
 * @property string|null $quote
 * @property string|null $summary
 * @property string|null $official_url
 * @property string $status
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property Carbon|null $published_at
 * @property-read PoliticalFigure|null $figure
 */
class PublicCommitment extends Model
{
    use EditorialState, HasAccountabilityUpdates, PoliticalRecord;

    protected $fillable = ['title', 'figure_id', 'made_by', 'made_on', 'deadline_on', 'sector', 'state', 'commitment_status', 'quote', 'summary', 'official_url'];

    protected function casts(): array
    {
        return ['made_on' => 'date', 'deadline_on' => 'date'];
    }

    /** @return BelongsTo<PoliticalFigure, $this> */
    public function figure(): BelongsTo
    {
        return $this->belongsTo(PoliticalFigure::class);
    }

    /** The linked official, only when that record is itself published and verified (an unchecked name is never shown). */
    public function liveFigure(): ?PoliticalFigure
    {
        return $this->figure?->isLive() ? $this->figure : null;
    }

    /** Who made the promise: the linked official when verified, otherwise the name as entered, otherwise a dash. */
    public function who(): string
    {
        return $this->liveFigure()->name ?? $this->made_by ?? '—';
    }

    public function statusLabel(): string
    {
        return Accountability::COMMITMENT_STATUSES[$this->commitment_status] ?? $this->commitment_status;
    }

    public function url(): string
    {
        return route('accountability.promise', $this->slug);
    }
}
