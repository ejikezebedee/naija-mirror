<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $ticket_id
 * @property string $form
 * @property string $kind
 * @property string $body
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read User|null $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopCareFile> $photos
 */
class ShopTicketMessage extends Model
{
    public const CUSTOMER = 'customer';

    public const STAFF = 'staff';

    /** For colleagues only. */
    public const NOTE = 'note';

    public const UPDATED_AT = null;

    protected $fillable = ['ticket_id', 'form', 'kind', 'body', 'user_id'];

    protected $hidden = ['body', 'form'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'user_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ShopCareFile, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ShopCareFile::class, 'message_id')->orderBy('id');
    }
}
