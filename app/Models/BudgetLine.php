<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\HasAccountabilityUpdates;
use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of an approved budget compared with what was released and spent (Budget Tracker).
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property int $fiscal_year
 * @property string $state
 * @property string $sector
 * @property string|null $agency
 * @property int|null $approved_ngn
 * @property int|null $released_ngn
 * @property int|null $spent_ngn
 * @property string|null $summary
 * @property string|null $official_url
 * @property string $status
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property Carbon|null $published_at
 */
class BudgetLine extends Model
{
    use EditorialState, HasAccountabilityUpdates, PoliticalRecord;

    protected $fillable = ['title', 'fiscal_year', 'state', 'sector', 'agency', 'approved_ngn', 'released_ngn', 'spent_ngn', 'summary', 'official_url'];

    protected function casts(): array
    {
        return ['fiscal_year' => 'integer', 'approved_ngn' => 'integer', 'released_ngn' => 'integer', 'spent_ngn' => 'integer'];
    }

    public function url(): string
    {
        return route('accountability.budgets', ['year' => $this->fiscal_year, 'state' => $this->state]).'#budget-'.$this->id;
    }
}
