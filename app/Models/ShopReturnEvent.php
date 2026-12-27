<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One thing that happened to a return. Holds nothing about the buyer.
 *
 * @property string $event
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read User|null $user
 */
class ShopReturnEvent extends Model
{
    public const LABELS = ['asked' => 'The buyer asked', 'withdrew' => 'The buyer withdrew from the order', 'by_shop' => 'The shop cancelled the order', 'told' => 'Email sent to the buyer', 'not_told' => 'The email to the buyer did not leave', 'approved' => 'Accepted', 'refused' => 'Refused', 'objected' => 'The buyer asked to look again', 'sent' => 'The buyer sent it',
        'received' => 'Arrived', 'inspected' => 'Checked', 'stopped' => 'Pieces the buyer does not have will not be sent any more', 'found' => 'A lost parcel arrived after all', 'money' => 'Refund handed over', 'other_amount' => 'Another amount went back than was asked for', 'replaced' => 'Free order made', 'closed' => 'Closed', 'cancelled' => 'The buyer took it back'];

    public const UPDATED_AT = null;

    protected $fillable = ['event', 'user_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The history of a return is append-only.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->event] ?? $this->event;
    }
}
