<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How many of one size are at a place that is not the main one. The main place has the rest of the product's number, so
 * the two can never disagree.
 *
 * @property int $place_id
 * @property int $product_id
 * @property string $option
 * @property int $quantity
 * @property string|null $shelf
 */
class StockLevel extends Model
{
    public $timestamps = false;

    protected $fillable = ['place_id', 'product_id', 'option', 'quantity', 'shelf'];

    protected $attributes = ['quantity' => 0];

    protected function casts(): array
    {
        return ['place_id' => 'integer', 'product_id' => 'integer', 'quantity' => 'integer'];
    }
}
