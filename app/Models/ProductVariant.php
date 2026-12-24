<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One size of a product, with its own code. The numbers follow the product's own row (App\Services\Shop\Stock); a size
 * the owner took away stays here, not active, so its code and history keep their meaning.
 *
 * @property int $product_id
 * @property string $option empty for a product without sizes
 * @property string|null $sku
 * @property string|null $sku_base the code before a number was added to keep it unique
 * @property int|null $stock null = no limit
 * @property bool $active
 * @property string|null $barcode
 * @property string|null $shelf where it lies at the main place
 * @property int $damaged here, but not for sale
 * @property \Illuminate\Support\Carbon|null $low_told_at
 */
class ProductVariant extends Model
{
    protected $attributes = ['damaged' => 0];

    protected $fillable = ['barcode', 'shelf', 'option', 'sku', 'sku_base', 'stock', 'active', 'position'];

    protected function casts(): array
    {
        return ['stock' => 'integer', 'damaged' => 'integer', 'low_told_at' => 'datetime', 'active' => 'boolean', 'position' => 'integer'];
    }
}
