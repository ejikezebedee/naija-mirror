<?php

namespace App\Models;

use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A question buyers ask, with the shop's own answer: about one product, or (without a product) about the whole shop.
 *
 * @property int $id
 * @property int|null $product_id
 * @property string $question
 * @property string $answer
 * @property-read Product|null $product
 */
class ProductQuestion extends Model
{
    protected $fillable = ['product_id', 'question', 'answer'];

    /** @return Collection<int, self> */
    public static function about(?Product $product): Collection
    {
        if (! ShopSwitch::Questions->isOn() || ! Tables::ready('product_questions')) {
            return new Collection;
        }

        return self::query()->where('product_id', $product?->id)->orderBy('id')->get();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
