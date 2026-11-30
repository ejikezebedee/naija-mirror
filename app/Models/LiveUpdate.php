<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiveUpdate extends Model
{
    protected $fillable = ['article_id', 'user_id', 'headline', 'body', 'pinned', 'posted_at'];

    protected function casts(): array
    {
        return ['pinned' => 'boolean', 'posted_at' => 'datetime'];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
