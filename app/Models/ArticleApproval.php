<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArticleApproval extends Model
{
    public const APPROVED = 'approved';

    public const CHANGES_REQUESTED = 'changes_requested';

    protected $fillable = ['article_id', 'user_id', 'content_hash', 'decision', 'note'];

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
