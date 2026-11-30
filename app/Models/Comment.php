<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Comment extends Model
{
    protected $fillable = ['article_id', 'display_name', 'body', 'status', 'fingerprint', 'moderated_by', 'moderated_at'];

    protected $hidden = ['fingerprint'];

    protected function casts(): array
    {
        return ['moderated_at' => 'datetime'];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }
}
