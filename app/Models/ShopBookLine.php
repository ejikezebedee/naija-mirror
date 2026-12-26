<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One side of a booking: an account, and an amount on the left (debit) or on the right (credit).
 *
 * @property int $id
 * @property int $booking_id
 * @property string $account
 * @property int $debit_minor
 * @property int $credit_minor
 * @property int|null $item_id
 * @property int|null $product_id
 * @property int|null $quantity
 */
class ShopBookLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['account', 'debit_minor', 'credit_minor', 'item_id', 'product_id', 'quantity'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The books are append-only.'));
        static::deleting(fn () => throw new LogicException('The books are append-only.'));
    }

    protected function casts(): array
    {
        return ['debit_minor' => 'integer', 'credit_minor' => 'integer', 'item_id' => 'integer', 'product_id' => 'integer', 'quantity' => 'integer'];
    }
}
