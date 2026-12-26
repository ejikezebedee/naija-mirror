<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What is different for one product in one channel.
 *
 * @property int $id
 * @property int $channel_id
 * @property int $product_id
 * @property bool $left_out
 * @property string|null $title
 * @property string|null $description
 */
class ShopChannelProduct extends Model
{
    protected $fillable = ['channel_id', 'product_id', 'left_out', 'title', 'description'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'left_out' => 'boolean'];
    }
}
