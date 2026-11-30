<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoliticalFigure extends Model
{
    use EditorialState, PoliticalRecord;

    protected $fillable = ['country_id', 'party_id', 'name', 'current_role', 'biography', 'official_url'];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(PoliticalParty::class, 'party_id');
    }

    public function sponsoredLegislation(): HasMany
    {
        return $this->hasMany(Legislation::class, 'sponsor_id');
    }

    /** @return HasMany<PoliticalOffice, $this> */
    public function offices(): HasMany
    {
        return $this->hasMany(PoliticalOffice::class, 'figure_id');
    }

    public function url(): string
    {
        return route('politics.data.person', $this->slug);
    }
}
