<?php

namespace App\Models;

use App\Services\Newsroom\NewsroomDesk;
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

    protected static function booted(): void
    {
        // A retraction of a story the automated newsroom wrote stops it until the owner resumes it (ARCHITECTURE.md §4).
        static::created(function (Correction $correction) {
            if ($correction->type === 'retraction'
                && Article::query()->whereKey($correction->article_id)->where('ai_generated', true)->exists()) {
                app(NewsroomDesk::class)->pause('retraction published on AI story #'.$correction->article_id);
            }
        });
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
