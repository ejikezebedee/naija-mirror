<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A warning about money for the office. Written down before its email is sent, and sent again until it left. Nothing about the
 * buyer is in it.
 *
 * @property int $id
 * @property int $order_id
 * @property string $what
 * @property \Illuminate\Support\Carbon|null $told_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property ShopOrder $order
 */
class MoneyAlert extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'shop_money_alerts';

    protected $fillable = ['order_id', 'what', 'told_at'];

    protected function casts(): array
    {
        return ['told_at' => 'datetime'];
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }
}
