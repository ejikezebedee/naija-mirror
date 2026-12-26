<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of what the office wrote for one place in the shop (App\Services\Shop\Contents).
 *
 * @property int $id
 * @property string $spot
 * @property array<string, mixed> $content
 * @property \Illuminate\Support\Carbon|null $published_at null: the draft
 * @property \Illuminate\Support\Carbon|null $ended_at null with a published_at: on show
 * @property int $edits how often the draft was saved
 * @property-read User|null $user
 */
class ShopContent extends Model
{
    protected $fillable = ['spot', 'content', 'published_at', 'ended_at', 'edits', 'user_id'];

    protected function casts(): array
    {
        return ['content' => 'array', 'published_at' => 'datetime', 'ended_at' => 'datetime', 'edits' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
