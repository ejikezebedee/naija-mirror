<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the post and customs ask about one piece of a product. Only what the owner typed; nothing here is guessed.
 *
 * @property int $product_id
 * @property int|null $weight_grams packed
 * @property int|null $length_mm
 * @property int|null $width_mm
 * @property int|null $height_mm
 * @property string|null $customs_name
 * @property string|null $hs_code
 * @property string|null $origin_country
 * @property array<string, int>|null $declared by currency, in the smallest unit
 */
class ProductParcel extends Model
{
    protected $fillable = ['product_id', 'weight_grams', 'length_mm', 'width_mm', 'height_mm', 'customs_name', 'hs_code', 'origin_country', 'declared'];

    protected function casts(): array
    {
        return ['weight_grams' => 'integer', 'length_mm' => 'integer', 'width_mm' => 'integer', 'height_mm' => 'integer', 'declared' => 'array'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
