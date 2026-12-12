<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $comment_id
 * @property string $reason
 * @property bool $counted
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 */
class CommentReport extends Model
{
    public const REASONS = [
        'abuse' => 'Abusive, hateful or harassing',
        'spam' => 'Spam or advertising',
        'personal' => 'Shares someone\'s personal information',
        'false' => 'Deliberately false or misleading',
        'other' => 'Breaks the house rules in another way',
    ];

    protected $fillable = ['comment_id', 'reason', 'reporter_hash', 'counted', 'reviewed_at'];

    protected $hidden = ['reporter_hash'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'counted' => 'boolean'];
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }
}
