<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The prices of a product from one moment on, as buyers saw them; null while it was not on show.
 *
 * @property int $product_id
 * @property array<string, int>|null $prices by currency
 * @property \Illuminate\Support\Carbon $created_at
 */
class ProductPriceStep extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['product_id', 'prices'];

    protected function casts(): array
    {
        return ['prices' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The history of prices is append-only.'));
    }
}
