<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\HasAccountabilityUpdates;
use App\Models\Concerns\PoliticalRecord;
use App\Support\Accountability;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A public project (road, school, clinic ...) tracked from announcement to completion.
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string $sector
 * @property string $state
 * @property string|null $lga
 * @property string|null $agency
 * @property string|null $contractor
 * @property int|null $figure_id
 * @property int|null $budget_ngn
 * @property int|null $released_ngn
 * @property int|null $spent_ngn
 * @property string $project_status
 * @property Carbon|null $announced_on
 * @property Carbon|null $expected_completion_on
 * @property Carbon|null $completed_on
 * @property string|null $summary
 * @property string|null $official_url
 * @property string $status
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property Carbon|null $published_at
 * @property Carbon $updated_at
 * @property-read PoliticalFigure|null $figure
 */
class PublicProject extends Model
{
    use EditorialState, HasAccountabilityUpdates, PoliticalRecord;

    protected $fillable = ['title', 'sector', 'state', 'lga', 'agency', 'contractor', 'figure_id', 'budget_ngn', 'released_ngn', 'spent_ngn',
        'project_status', 'announced_on', 'expected_completion_on', 'completed_on', 'summary', 'official_url'];

    protected function casts(): array
    {
        return ['announced_on' => 'date', 'expected_completion_on' => 'date', 'completed_on' => 'date',
            'budget_ngn' => 'integer', 'released_ngn' => 'integer', 'spent_ngn' => 'integer'];
    }

    /** @return BelongsTo<PoliticalFigure, $this> */
    public function figure(): BelongsTo
    {
        return $this->belongsTo(PoliticalFigure::class);
    }

    /** @return HasMany<CommunityReport, $this> */
    public function communityReports(): HasMany
    {
        return $this->hasMany(CommunityReport::class, 'project_id');
    }

    public function isOverdue(): bool
    {
        return $this->expected_completion_on !== null && $this->expected_completion_on->isPast()
            && ! in_array($this->project_status, ['completed', 'abandoned'], true);
    }

    public function statusLabel(): string
    {
        return Accountability::PROJECT_STATUSES[$this->project_status] ?? $this->project_status;
    }

    public function url(): string
    {
        return route('accountability.project', $this->slug);
    }
}
