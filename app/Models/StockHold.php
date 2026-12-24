<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pieces kept for somebody who is paying now (App\Services\Shop\ShopCheckout::hold). It ends by itself.
 *
 * @property int $order_id
 * @property int $product_id
 * @property string $option empty for a product without sizes
 * @property int $quantity
 * @property int $later promised for later, because fewer were there
 * @property \Illuminate\Support\Carbon $until
 */
class StockHold extends Model
{
    public $timestamps = false;

    protected $fillable = ['order_id', 'product_id', 'option', 'quantity', 'later', 'until'];

    protected function casts(): array
    {
        return ['order_id' => 'integer', 'product_id' => 'integer', 'quantity' => 'integer', 'later' => 'integer', 'until' => 'datetime'];
    }
}
