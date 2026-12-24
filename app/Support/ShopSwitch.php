<?php

namespace App\Support;

use App\Models\Setting;

/**
 * The shop's own switches, on the Shop screen. A new part of the shop adds a case here and asks isOn(); the owner then
 * turns it off without a release. Kept as settings, so every change has its old value and who made it. The switch for
 * the whole shop is features.shop in Publisher settings.
 */
enum ShopSwitch: string
{
    case Orders = 'orders';

    public function label(): string
    {
        return match ($this) {
            self::Orders => 'Take new orders',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::Orders => 'Off: the shop stays open to look at, and products say “Available soon”. People who ordered already can still pay and download.',
        };
    }

    public function isOn(): bool
    {
        return (bool) Setting::get($this->key(), true);
    }

    public function key(): string
    {
        return 'shop.switch.'.$this->value;
    }
}
