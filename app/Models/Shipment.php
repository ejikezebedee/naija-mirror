<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One parcel of an order. Written only by App\Services\Shop\Shipping\Parcels.
 *
 * @property int $order_id
 * @property int $number the first, second … parcel of its order
 * @property string $status
 * @property string $carrier the connection that booked it (Carriers); "hand" for all now
 * @property string|null $carrier_name
 * @property string|null $tracking
 * @property string|null $tracking_url
 * @property int|null $weight_grams
 * @property int|null $cost_minor what the owner paid the carrier
 * @property string|null $cost_currency
 * @property string|null $form_id the form it came from, so pressing twice makes one parcel
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $delivered_at
 * @property-read ShopOrder $order
 */
class Shipment extends Model
{
    public const PACKING = 'packing';

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const UNDELIVERABLE = 'undeliverable';

    public const RETURNED = 'returned';

    public const LOST = 'lost';

    public const DAMAGED = 'damaged';

    public const CANCELLED = 'cancelled';

    /** What can happen next to a parcel. */
    public const NEXT = [
        self::PACKING => [self::SENT, self::CANCELLED],
        self::SENT => [self::DELIVERED, self::UNDELIVERABLE, self::RETURNED, self::LOST, self::DAMAGED],
        self::UNDELIVERABLE => [self::DELIVERED, self::RETURNED, self::LOST, self::DAMAGED],
        self::DELIVERED => [self::RETURNED, self::DAMAGED, self::UNDELIVERABLE],
        self::LOST => [self::DELIVERED, self::RETURNED],
        self::DAMAGED => [self::RETURNED],
        self::RETURNED => [],
        self::CANCELLED => [],
    ];

    /** Its pieces belong to this parcel; in every other state they can go into a new one. */
    public const HOLDS = [self::PACKING, self::SENT, self::UNDELIVERABLE, self::DELIVERED];

    /** Chosen from a list and never typed, so no buyer's details end up in the history. */
    public const REASONS = ['address' => 'The address is wrong or incomplete', 'absent' => 'Nobody was there', 'refused' => 'The buyer did not take it', 'unclaimed' => 'It was not collected in time', 'customs' => 'Customs did not let it through', 'other' => 'Another reason'];

    protected $fillable = ['order_id', 'number', 'status', 'carrier', 'carrier_name', 'tracking', 'tracking_url', 'weight_grams', 'cost_minor', 'cost_currency', 'form_id', 'sent_at', 'delivered_at'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'weight_grams' => 'integer', 'cost_minor' => 'integer', 'sent_at' => 'datetime', 'delivered_at' => 'datetime'];
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return HasMany<ShipmentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ShipmentItem::class)->orderBy('id');
    }

    /** @return HasMany<ShipmentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->orderBy('id');
    }

    /** For the office. */
    public static function label(string $status, bool $collect): string
    {
        return match ($status) {
            self::PACKING => 'Being packed',
            self::SENT => $collect ? 'Ready to collect' : 'Sent',
            self::DELIVERED => $collect ? 'Collected' : 'Delivered',
            self::UNDELIVERABLE => $collect ? 'Not collected' : 'Could not be delivered',
            self::RETURNED => $collect ? 'Taken back' : 'Came back to us',
            self::LOST => 'Lost',
            self::DAMAGED => 'Arrived damaged',
            self::CANCELLED => 'Unpacked again',
            default => $status,
        };
    }
}
