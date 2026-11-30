<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array<string, mixed>|null $snapshot
 * @property int|null $revision
 */
class ArticleRevision extends Model
{
    protected $fillable = ['article_id', 'user_id', 'snapshot', 'revision', 'event'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'revision' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }
}
