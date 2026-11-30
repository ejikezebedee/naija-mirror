<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A government body: a legislature, ministry, court, electoral commission, agency or council.
 *
 * @property int $id
 * @property int $country_id
 * @property string $name
 * @property string $slug
 * @property string $branch
 * @property string|null $summary
 * @property string|null $official_url
 * @property string $status
 * @property int|null $verified_by
 * @property \Illuminate\Support\Carbon|null $verified_at
 * @property \Illuminate\Support\Carbon|null $published_at
 */
class PoliticalInstitution extends Model
{
    use EditorialState, PoliticalRecord;

    public const BRANCHES = [
        'executive' => 'Executive',
        'legislature' => 'Legislature',
        'judiciary' => 'Judiciary',
        'electoral' => 'Electoral body',
        'agency' => 'Independent agency or commission',
        'subnational' => 'State or local government',
    ];

    protected $fillable = ['country_id', 'name', 'branch', 'summary', 'official_url'];

    /** @return BelongsTo<Country, $this> */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /** @return HasMany<PoliticalOffice, $this> */
    public function offices(): HasMany
    {
        return $this->hasMany(PoliticalOffice::class, 'institution_id');
    }

    public function branchLabel(): string
    {
        return self::BRANCHES[$this->branch] ?? $this->branch;
    }

    public function url(): string
    {
        return route('politics.data.institution', $this->slug);
    }
}
