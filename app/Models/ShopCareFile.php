<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A photo of a buyer or of the office, on the private disk. Made and deleted by App\Services\Shop\Care\CareFiles.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $return_id
 * @property int|null $message_id
 * @property string $path
 * @property int $size
 */
class ShopCareFile extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['uuid', 'return_id', 'message_id', 'path', 'size'];

    protected $hidden = ['path'];
}
