<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Correction extends Model
{
    public const TYPES = [
        'correction' => 'Correction',
        'clarification' => 'Clarification',
        'update' => 'Update',
        'editors_note' => 'Editor’s note',
        'retraction' => 'Retraction',
    ];

    protected $fillable = ['article_id', 'user_id', 'type', 'note', 'published_at'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function label(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }
}
