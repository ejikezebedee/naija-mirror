<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An answer the owner wrote once, for colleagues to start from. Holds nothing about a buyer.
 *
 * @property int $id
 * @property string $title
 * @property string $body
 */
class ShopReadyAnswer extends Model
{
    protected $fillable = ['title', 'body'];
}
