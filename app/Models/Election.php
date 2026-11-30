<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Election extends Model
{
    use EditorialState, PoliticalRecord;

    /** @var array<string, string> type key => label */
    public const TYPES = [
        'presidential' => 'Presidential',
        'governorship' => 'Governorship',
        'senatorial' => 'Senatorial',
        'house_of_representatives' => 'House of Representatives',
        'state_assembly' => 'State assembly',
        'local_government' => 'Local government',
        'by_election' => 'By-election',
        'referendum' => 'Referendum',
        'other' => 'Other',
    ];

    protected $fillable = ['country_id', 'name', 'election_type', 'scope', 'election_date', 'summary', 'official_url'];

    protected function casts(): array
    {
        return ['election_date' => 'date'];
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(ElectionResult::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->election_type] ?? $this->election_type;
    }

    public function url(): string
    {
        return route('politics.data.election', $this->slug);
    }
}
