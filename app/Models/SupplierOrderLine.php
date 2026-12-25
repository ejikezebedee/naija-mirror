<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pieces of one line of a customer's order, with the names of that day.
 *
 * @property int $supplier_order_id
 * @property int $item_id
 * @property int|null $product_id
 * @property string $option
 * @property string $name
 * @property string|null $sku
 * @property string|null $their_code
 * @property int $quantity
 * @property int|null $unit_minor what one costs; null = not written down
 * @property int|null $again_of the job whose bad pieces these replace; the buyer paid for them already
 * @property-read ShopOrderItem|null $item
 * @property-read Product|null $product
 * @property-read SupplierOrder $supplierOrder
 */
class SupplierOrderLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['item_id', 'product_id', 'option', 'name', 'sku', 'their_code', 'quantity', 'unit_minor', 'again_of', 'form'];

    protected function casts(): array
    {
        return ['item_id' => 'integer', 'product_id' => 'integer', 'quantity' => 'integer', 'unit_minor' => 'integer', 'again_of' => 'integer'];
    }

    /** @return BelongsTo<ShopOrderItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ShopOrderItem::class, 'item_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<SupplierOrder, $this> */
    public function supplierOrder(): BelongsTo
    {
        return $this->belongsTo(SupplierOrder::class);
    }

    public function label(): string
    {
        return $this->name.($this->option === '' ? '' : ', '.$this->option);
    }
}
