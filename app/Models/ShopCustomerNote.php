<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a colleague noted about a buyer. Only for the office.
 *
 * @property int $id
 * @property string $email_hash
 * @property string $body
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read User|null $user
 */
class ShopCustomerNote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['email_hash', 'body', 'user_id'];

    protected $hidden = ['body'];

    protected function casts(): array
    {
        return ['body' => 'encrypted'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
