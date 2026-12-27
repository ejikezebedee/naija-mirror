<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One thing that happened to an order. Holds nothing about the buyer: it outlives their address.
 *
 * @property string $event
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read User|null $user
 */
class ShopOrderEvent extends Model
{
    public const LABELS = ['placed' => 'Order placed', 'pay_opened' => 'Payment page opened', 'pay_failed' => 'Payment page did not open', 'pay_closed' => 'The payment failed', 'points_gone' => 'Points were used for another order', 'paid' => 'Paid', 'short' => 'Not enough left', 'receipt' => 'Receipt emailed', 'recall_told' => 'Buyer told about a recall', 'sent' => 'Parcel sent',
        'tracking' => 'Tracking changed', 'refunded' => 'Refund recorded',
        'pay_again' => 'Payment declined; a new payment page opened', 'paid_twice' => 'Paid a second time', 'disputed' => 'The buyer’s bank questions the payment', 'dispute_closed' => 'The bank’s question is closed',
        'refund_asked' => 'Refund asked for', 'refund_declined' => 'Refund: said no', 'refund_sent' => 'Refund sent to the payment company', 'refund_failed' => 'Refund did not go through', 'refunded_part' => 'Part of the money given back',
        'extra_back' => 'The second payment was given back', 'refund_told' => 'Buyer told about the refund',
        'held' => 'Put on hold', 'released' => 'Hold ended', 'address' => 'Delivery address corrected', 'size' => 'Size changed before sending', 'cancelled' => 'Cancelled by the shop'];

    public const UPDATED_AT = null;

    protected $fillable = ['event', 'user_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Order history is append-only.'));
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->event] ?? $this->event;
    }
}
