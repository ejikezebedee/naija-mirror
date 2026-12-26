<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one piece costs a company from a number of pieces on.
 *
 * @property int $id
 * @property int $price_list_id
 * @property int $product_id
 * @property string $currency
 * @property int $from_quantity
 * @property int $unit_minor
 * @property-read Product $product
 */
class ShopPriceListLine extends Model
{
    protected $fillable = ['price_list_id', 'product_id', 'currency', 'from_quantity', 'unit_minor'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'from_quantity' => 'integer', 'unit_minor' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
