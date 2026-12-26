<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What the owner chose for the file of a product. It counts for new orders only.
 *
 * @property int $product_id
 * @property int|null $most how often a buyer can download it; null = no limit
 * @property int|null $days for how many days after paying; null = no limit
 * @property string|null $licence what the buyer may do with it, in the owner's words
 * @property bool $updates buyers get later versions too
 * @property string|null $preview_path some pages or a picture everyone may see
 * @property string|null $preview_name
 */
class ProductFileRule extends Model
{
    protected $fillable = ['product_id', 'most', 'days', 'licence', 'updates', 'preview_path', 'preview_name'];

    protected $attributes = ['updates' => true];

    protected $hidden = ['preview_path'];

    protected function casts(): array
    {
        return ['most' => 'integer', 'days' => 'integer', 'updates' => 'boolean'];
    }
}
