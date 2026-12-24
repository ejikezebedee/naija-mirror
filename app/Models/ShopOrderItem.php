<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of an order, with the name and price of that day.
 *
 * @property int $order_id
 * @property int|null $product_id
 * @property string $name
 * @property string|null $option
 * @property string|null $sku the size's code on that day
 * @property int $quantity
 * @property int $unit_minor
 * @property-read Product|null $product
 */
class ShopOrderItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['product_id', 'name', 'option', 'sku', 'quantity', 'unit_minor'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_minor' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function label(): string
    {
        return $this->name.($this->option === null ? '' : ', '.$this->option).($this->quantity > 1 ? ' × '.$this->quantity : '');
    }

    public function total(string $currency): string
    {
        return $this->unit_minor === 0 ? 'Free' : Money::label($this->unit_minor * $this->quantity, $currency);
    }
}
