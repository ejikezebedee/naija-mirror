<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One download of a file somebody bought. Holds nothing about the person or their device.
 *
 * @property int $order_item_id
 * @property int|null $version_id
 * @property bool $by_link
 * @property int $again how often it started again or went on without counting
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read ProductVersion|null $version
 */
class ShopFileDownload extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['order_item_id', 'version_id', 'by_link', 'again'];

    protected $attributes = ['again' => 0];

    protected function casts(): array
    {
        return ['by_link' => 'boolean', 'again' => 'integer'];
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ProductVersion, $this> */
    public function version(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ProductVersion::class, 'version_id');
    }
}
