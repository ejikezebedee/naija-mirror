<?php

namespace App\Models;

use App\Models\Concerns\EditorialState;
use App\Models\Concerns\PoliticalRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Legislation extends Model
{
    use EditorialState, PoliticalRecord;

    /** @var array<string, string> stage key => label */
    public const STAGES = [
        'introduced' => 'Introduced',
        'first_reading' => 'First reading',
        'second_reading' => 'Second reading',
        'committee' => 'In committee',
        'third_reading' => 'Third reading',
        'passed_chamber' => 'Passed one chamber',
        'passed_both' => 'Passed both chambers',
        'assent' => 'Awaiting or given assent',
        'enacted' => 'Enacted',
        'withdrawn' => 'Withdrawn',
        'lapsed' => 'Lapsed',
        'rejected' => 'Rejected',
    ];

    protected $table = 'legislation';

    protected $fillable = [
        'country_id', 'sponsor_id', 'title', 'bill_number', 'chamber', 'summary', 'current_stage', 'introduced_on', 'official_url',
    ];

    protected function casts(): array
    {
        return ['introduced_on' => 'date'];
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(PoliticalFigure::class, 'sponsor_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(LegislationEvent::class)->orderBy('occurred_on')->orderBy('id');
    }

    public function stageLabel(): string
    {
        return self::STAGES[$this->current_stage] ?? $this->current_stage;
    }

    public function url(): string
    {
        return route('politics.data.bill', $this->slug);
    }
}
