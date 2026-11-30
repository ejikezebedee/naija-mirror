<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoliticalParty extends Model
{
    use EditorialState, PoliticalRecord;

    protected $fillable = ['country_id', 'name', 'abbreviation', 'summary', 'official_url'];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function figures(): HasMany
    {
        return $this->hasMany(PoliticalFigure::class, 'party_id');
    }

    public function url(): string
    {
        return route('politics.data.party', $this->slug);
    }
}
