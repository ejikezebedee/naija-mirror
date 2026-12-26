<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the buyer of one file was promised on that day (App\Services\Shop\Files\FileRights).
 *
 * @property int $id
 * @property string $uuid the key of links for another device; it does not open the order
 * @property int $order_item_id
 * @property int|null $version_id the version they bought
 * @property int|null $most
 * @property int|null $days
 * @property string|null $licence
 * @property bool $updates
 * @property int $extra
 * @property \Illuminate\Support\Carbon|null $longer_until
 * @property \Illuminate\Support\Carbon|null $stopped_at
 * @property bool $tell
 * @property int|null $told_number
 * @property-read ShopOrderItem $item
 * @property-read ProductVersion|null $version
 */
class ShopFileRight extends Model
{
    protected $fillable = ['uuid', 'order_item_id', 'version_id', 'most', 'days', 'licence', 'updates', 'extra', 'longer_until', 'stopped_at', 'tell', 'told_number'];

    protected $attributes = ['updates' => true, 'extra' => 0, 'tell' => false];

    protected function casts(): array
    {
        return ['most' => 'integer', 'days' => 'integer', 'updates' => 'boolean', 'extra' => 'integer', 'longer_until' => 'datetime', 'stopped_at' => 'datetime', 'tell' => 'boolean', 'told_number' => 'integer'];
    }

    /** @return BelongsTo<ShopOrderItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ShopOrderItem::class, 'order_item_id');
    }

    /** @return BelongsTo<ProductVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(ProductVersion::class, 'version_id');
    }
}
