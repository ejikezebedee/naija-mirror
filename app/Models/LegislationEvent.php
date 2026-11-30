<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegislationEvent extends Model
{
    protected $fillable = ['stage', 'occurred_on', 'description', 'source_name', 'source_url'];

    protected function casts(): array
    {
        return ['occurred_on' => 'date'];
    }

    public function legislation(): BelongsTo
    {
        return $this->belongsTo(Legislation::class);
    }

    public function stageLabel(): string
    {
        return Legislation::STAGES[$this->stage] ?? $this->stage;
    }
}
