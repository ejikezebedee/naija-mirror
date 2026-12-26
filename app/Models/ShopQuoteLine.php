<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $quote_id
 * @property int|null $product_id
 * @property string $name as it was called when they asked
 * @property string|null $option
 * @property int $quantity
 * @property int|null $unit_minor typed by the owner
 * @property-read Product|null $product
 */
class ShopQuoteLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['quote_id', 'product_id', 'name', 'option', 'quantity', 'unit_minor'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'quantity' => 'integer', 'unit_minor' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
