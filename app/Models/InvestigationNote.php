<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An entry in an investigation's log. Append-only: there is no way to edit or delete one in the application.
 *
 * @property int $id
 * @property int $investigation_id
 * @property int|null $user_id
 * @property string $body
 * @property Carbon $created_at
 * @property-read User|null $author
 */
class InvestigationNote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['investigation_id', 'user_id', 'body'];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
