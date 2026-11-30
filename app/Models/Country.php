<?php

namespace App\Models;

use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Country extends Model
{
    use PoliticalRecord;

    protected $fillable = ['name', 'iso_code', 'summary', 'position'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function parties(): HasMany
    {
        return $this->hasMany(PoliticalParty::class);
    }

    public function figures(): HasMany
    {
        return $this->hasMany(PoliticalFigure::class);
    }

    public function legislation(): HasMany
    {
        return $this->hasMany(Legislation::class);
    }

    public function elections(): HasMany
    {
        return $this->hasMany(Election::class);
    }

    public function url(): string
    {
        return route('politics.data.country', $this);
    }
}
