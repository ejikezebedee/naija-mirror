<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Prices for companies, every one typed by the owner.
 *
 * @property int $id
 * @property string $name
 * @property array<string, int>|null $least the smallest order by currency, in minor units
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopPriceListLine> $lines
 */
class ShopPriceList extends Model
{
    protected $fillable = ['name', 'least'];

    protected function casts(): array
    {
        return ['least' => 'array'];
    }

    /** @return HasMany<ShopPriceListLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ShopPriceListLine::class, 'price_list_id')->orderBy('product_id')->orderBy('currency')->orderBy('from_quantity');
    }

    /** @return HasMany<ShopCompany, $this> */
    public function companies(): HasMany
    {
        return $this->hasMany(ShopCompany::class, 'price_list_id');
    }
}
