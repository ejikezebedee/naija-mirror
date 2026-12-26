<?php

namespace App\Models;

use App\Services\Shop\Channels\ChannelKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A file with the products for one other site. Nothing is sent anywhere: the other site reads the file, if the owner gives it the address.
 *
 * @property int $id
 * @property ChannelKind $key
 * @property bool $is_on
 * @property string $token
 * @property string $currency
 * @property \Illuminate\Support\Carbon|null $read_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopChannelProduct> $changes
 */
class ShopChannel extends Model
{
    protected $fillable = ['key', 'is_on', 'token', 'currency', 'read_at'];

    protected $hidden = ['token'];

    protected $attributes = ['is_on' => false];

    protected function casts(): array
    {
        return ['key' => ChannelKind::class, 'is_on' => 'boolean', 'read_at' => 'datetime'];
    }

    public static function newToken(): string
    {
        return Str::random(48);
    }

    public function address(): string
    {
        return route('shop.channel', [$this->key->value, $this->token]);
    }

    /** @return HasMany<ShopChannelProduct, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(ShopChannelProduct::class, 'channel_id');
    }
}
