<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How a product is made. A new production job starts with this.
 *
 * @property int $product_id
 * @property string|null $method
 * @property string|null $blank
 * @property string|null $colour
 * @property string|null $neck_label
 * @property string|null $packaging
 * @property string|null $note
 */
class ProductMaking extends Model
{
    public const FIELDS = ['method', 'blank', 'colour', 'neck_label', 'packaging', 'note'];

    protected $fillable = ['product_id', ...self::FIELDS];
}
