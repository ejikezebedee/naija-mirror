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
 */
class ShopOrderEvent extends Model
{
    public const LABELS = ['placed' => 'Order placed', 'pay_opened' => 'Payment page opened', 'pay_failed' => 'Payment page did not open', 'paid' => 'Paid', 'short' => 'Not enough left', 'receipt' => 'Receipt emailed', 'sent' => 'Parcel sent',
        'tracking' => 'Tracking changed', 'refunded' => 'Refund recorded'];

    public const UPDATED_AT = null;

    protected $fillable = ['event', 'user_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Order history is append-only.'));
    }

    public function label(): string
    {
        return self::LABELS[$this->event] ?? $this->event;
    }
}
