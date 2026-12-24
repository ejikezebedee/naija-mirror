<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $stocktake_id
 * @property int $product_id
 * @property string $option
 * @property int $expected what the site said when this was written down, so a sale after that is not taken for a loss
 * @property int $counted
 */
class StocktakeLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['stocktake_id', 'product_id', 'option', 'expected', 'counted'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'expected' => 'integer', 'counted' => 'integer'];
    }

    public function difference(): int
    {
        return $this->counted - $this->expected;
    }
}
