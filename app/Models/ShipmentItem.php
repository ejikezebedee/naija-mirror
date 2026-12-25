<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many pieces of one order line are in a parcel.
 *
 * @property int $shipment_id
 * @property int $order_item_id
 * @property int $quantity
 * @property int $taken pieces that left the stock again for it, because the first ones were lost or put back
 * @property int $put_back pieces that came back into the stock from it
 * @property-read ShopOrderItem $line
 */
class ShipmentItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['shipment_id', 'order_item_id', 'quantity', 'taken', 'put_back'];

    protected $attributes = ['taken' => 0, 'put_back' => 0];

    protected function casts(): array
    {
        return ['shipment_id' => 'integer', 'order_item_id' => 'integer', 'quantity' => 'integer', 'taken' => 'integer', 'put_back' => 'integer'];
    }

    /** @return BelongsTo<ShopOrderItem, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(ShopOrderItem::class, 'order_item_id');
    }

    /** "Example shirt, M × 2" */
    public function label(): string
    {
        return $this->line->name.($this->line->option === null ? '' : ', '.$this->line->option).($this->quantity > 1 ? ' × '.$this->quantity : '');
    }
}
