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
 * @property int|null $artwork_id what the customer approved, when the design is theirs
 * @property int $owed pieces paid for that were not there; new stock goes to them first
 * @property int|null $put_back pieces a refund put back into the stock; null before that column is there
 * @property int|null $kept_out pieces that are not sent any more and cannot be sold to others
 * @property int|null $came_back pieces the buyer sent back in a return; null before that column is there
 * @property int|null $stopped pieces that never left and will not be sent
 * @property string|null $later_note what the buyer read about pieces that come later
 * @property-read Product|null $product
 * @property-read OrderArtwork|null $artwork
 */
class ShopOrderItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['product_id', 'name', 'option', 'sku', 'quantity', 'unit_minor', 'artwork_id', 'owed', 'put_back', 'came_back', 'stopped', 'kept_out', 'later_note'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_minor' => 'integer', 'artwork_id' => 'integer', 'owed' => 'integer', 'put_back' => 'integer', 'came_back' => 'integer', 'kept_out' => 'integer', 'stopped' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<OrderArtwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(OrderArtwork::class);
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
