<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One size on a purchase, with the name of that day.
 *
 * @property int $purchase_id
 * @property int|null $product_id
 * @property string $option
 * @property string $name
 * @property string|null $sku
 * @property int $quantity
 * @property int|null $unit_minor what one costs; null = not written down
 * @property int $received in good order
 * @property int $damaged
 */
class PurchaseLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['purchase_id', 'product_id', 'option', 'name', 'sku', 'quantity', 'unit_minor', 'received', 'damaged'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'quantity' => 'integer', 'unit_minor' => 'integer', 'received' => 'integer', 'damaged' => 'integer'];
    }

    public function label(): string
    {
        return $this->name.($this->option === '' ? '' : ', '.$this->option);
    }

    public function open(): int
    {
        return max(0, $this->quantity - $this->received - $this->damaged);
    }
}
