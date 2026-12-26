<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One booking in the shop's books, written by App\Services\Shop\Finance\Ledger. Never changed: a mistake is taken back by the
 * opposite booking.
 *
 * @property int $id
 * @property string $source
 * @property int $version
 * @property string $kind
 * @property string $currency
 * @property \Illuminate\Support\Carbon $happened_on
 * @property \Illuminate\Support\Carbon $booked_on
 * @property int|null $order_id
 * @property int|null $reverses_id
 * @property string $hash
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read ShopOrder|null $order
 */
class ShopBooking extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['sale' => 'Sale', 'refund' => 'Money given back', 'twice' => 'Paid twice', 'fee' => 'Fee of the payment company', 'goods' => 'Cost of what was sold', 'back' => 'Came back to the shelf', 'lost' => 'Lost, damaged or used', 'found' => 'There after all',
        'received' => 'Arrived from a supplier', 'purchase_delivery' => 'Delivery of a purchase', 'supplier' => 'Supplier order', 'supplier_paid' => 'Paid to a supplier', 'making' => 'Made in your workshop', 'parcel' => 'Paid to the carrier',
        'commission' => 'Commission of a partner', 'partner_paid' => 'Paid to a partner', 'note' => 'Typed by you'];

    protected $fillable = ['source', 'version', 'kind', 'currency', 'happened_on', 'booked_on', 'order_id', 'reverses_id', 'user_id', 'hash'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The books are append-only.'));
        static::deleting(fn () => throw new LogicException('The books are append-only.'));
    }

    protected function casts(): array
    {
        return ['version' => 'integer', 'happened_on' => 'date', 'booked_on' => 'date', 'order_id' => 'integer', 'reverses_id' => 'integer'];
    }

    /** @return HasMany<ShopBookLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ShopBookLine::class, 'booking_id')->orderBy('id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ShopOrder, $this> */
    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    public function label(): string
    {
        return ($this->reverses_id === null ? '' : 'Taken back: ').(self::KINDS[$this->kind] ?? $this->kind);
    }
}
