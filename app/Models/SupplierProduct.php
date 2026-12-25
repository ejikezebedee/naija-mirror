<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a supplier calls one of our sizes, and how many they said they have. Somebody wrote it down; nothing asks the supplier.
 *
 * @property int $supplier_id
 * @property int $product_id
 * @property string $option
 * @property string|null $code
 * @property int|null $available
 * @property \Illuminate\Support\Carbon|null $checked_at
 * @property int|null $cost_minor what one costs, as the owner was told
 * @property string|null $currency
 * @property int|null $min_quantity
 * @property int|null $turn 1 = asked first
 * @property-read Product|null $product
 * @property-read Supplier $supplier
 */
class SupplierProduct extends Model
{
    public $timestamps = false;

    protected $fillable = ['supplier_id', 'product_id', 'option', 'code', 'available', 'checked_at', 'cost_minor', 'currency', 'min_quantity', 'turn'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'available' => 'integer', 'checked_at' => 'datetime', 'cost_minor' => 'integer', 'min_quantity' => 'integer', 'turn' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
