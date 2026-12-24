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
 * @property-read Product|null $product
 */
class SupplierProduct extends Model
{
    public $timestamps = false;

    protected $fillable = ['supplier_id', 'product_id', 'option', 'code', 'available', 'checked_at'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'available' => 'integer', 'checked_at' => 'datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
