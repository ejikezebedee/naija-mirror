<?php

namespace App\Models;

use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product on a signed-in customer's wish list.
 *
 * @property int $id
 * @property string $email_hash
 * @property int $product_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Product|null $product
 */
class ShopWish extends Model
{
    /** How many one customer can keep. */
    public const MOST = 100;

    public const UPDATED_AT = null;

    protected $fillable = ['email_hash', 'product_id'];

    public static function open(): bool
    {
        return ShopSwitch::Wishes->isOn() && Tables::ready('shop_wishes');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
