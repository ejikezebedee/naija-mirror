<?php

namespace App\Support;

use App\Models\Setting;

/** Where the shop writes to its owner. */
final class ShopOffice
{
    /**
     * Straight from the database: a payment is written down and a warning about money leaves also while the cache is away.
     */
    public static function email(): ?string
    {
        $to = Setting::uncached('shop.notify_email') ?? Setting::uncached('notifications.enquiries_email');

        return is_string($to) ? $to : null;
    }
}
