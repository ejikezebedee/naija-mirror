<?php

namespace App\Services\Shop\Shipping;

use App\Models\Setting;

/** Somebody brings the parcel to any carrier and types its name and number. Works without a contract or a connection. */
final class ByHand implements Carrier
{
    public const KEY = 'hand';

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return 'By hand';
    }

    public function needs(): ?string
    {
        return null;
    }

    public function book(array $typed): array
    {
        $own = collect((array) Setting::get('shop.carriers', []))->first(fn (array $c) => mb_strtolower($c['name']) === mb_strtolower((string) $typed['carrier_name']));

        return ['carrier_name' => $own['name'] ?? $typed['carrier_name'], 'tracking' => $typed['tracking'], 'tracking_url' => Tracking::link($own['pattern'] ?? null, $typed['tracking'])];
    }
}
