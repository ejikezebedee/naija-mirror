<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A term in office held by a person. Without an end date it is a current office; with one it is
 * a historical record. Shown on the person's and the institution's pages.
 *
 * @property int $id
 * @property int $figure_id
 * @property int|null $institution_id
 * @property string $title
 * @property string $slug
 * @property string|null $jurisdiction
 * @property \Illuminate\Support\Carbon|null $started_on
 * @property \Illuminate\Support\Carbon|null $ended_on
 * @property string|null $summary
 * @property string|null $official_url
 * @property string $status
 * @property int|null $verified_by
 * @property \Illuminate\Support\Carbon|null $verified_at
 * @property \Illuminate\Support\Carbon|null $published_at
 */
class PoliticalOffice extends Model
{
    use EditorialState, PoliticalRecord;

    protected $fillable = ['figure_id', 'institution_id', 'title', 'jurisdiction', 'started_on', 'ended_on', 'summary', 'official_url'];

    protected function casts(): array
    {
        return ['started_on' => 'date', 'ended_on' => 'date'];
    }

    /** @return BelongsTo<PoliticalFigure, $this> */
    public function figure(): BelongsTo
    {
        return $this->belongsTo(PoliticalFigure::class, 'figure_id');
    }

    /** @return BelongsTo<PoliticalInstitution, $this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(PoliticalInstitution::class, 'institution_id');
    }

    public function isCurrent(): bool
    {
        return $this->ended_on === null;
    }

    /** "2019 – 2023", "Since May 2023" or "Dates not recorded". */
    public function period(): string
    {
        $from = $this->started_on?->format('j M Y');
        $to = $this->ended_on?->format('j M Y');

        return match (true) {
            $from && $to => $from.' – '.$to,
            $from !== null => 'Since '.$from,
            $to !== null => 'Until '.$to,
            default => 'Dates not recorded',
        };
    }

    /** Terms have no page of their own: they are listed on the officeholder's page. */
    public function url(): string
    {
        return $this->figure->url().'#offices';
    }
}
