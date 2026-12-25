<?php

namespace App\Services\Shop\Shipping;

use App\Models\Product;
use App\Models\ProductParcel;
use App\Models\Setting;

/** How heavy an order is, from what the owner typed about each product. Whole grams, never a guess. */
final class Load
{
    /**
     * Null when the weight of something in it is not known. A large light piece counts by its size only when the owner
     * entered the number his carrier divides by.
     *
     * @param  iterable<array{product: Product, quantity: int}>  $lines
     */
    public static function grams(iterable $lines): ?int
    {
        $posted = collect($lines)->filter(fn (array $line) => $line['product']->isPosted());
        // Asked only when a price depends on it.
        if ($posted->isEmpty() || ! Zones::weigh()) {
            return null;
        }
        $parcels = ProductParcel::query()->whereIn('product_id', $posted->pluck('product.id')->unique()->all())->get()->keyBy('product_id');
        $divisor = Setting::get('shop.volume_divisor');
        $grams = 0;
        foreach ($posted as $line) {
            $one = $parcels->get($line['product']->id);
            if ($one?->weight_grams === null) {
                return null;
            }
            // cm³ divided by the number is kilograms, so mm³ divided by it is grams.
            $size = is_int($divisor) && $divisor > 0 && $one->length_mm && $one->width_mm && $one->height_mm ? (int) ceil($one->length_mm * $one->width_mm * $one->height_mm / $divisor) : 0;
            $grams += max($one->weight_grams, $size) * $line['quantity'];
        }

        return $grams;
    }

    /** "0.5", "0,5" or "2 kg" in whole grams; null when it is not a weight. */
    public static function typed(mixed $kilos): ?int
    {
        if (! is_scalar($kilos) || preg_match('/^(\d{1,4})(?:[.,](\d{1,3}))?\s*(?:kg)?$/i', trim((string) $kilos), $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 1000 + (int) str_pad($m[2] ?? '', 3, '0');
    }

    /** "0.5" for 500 grams. */
    public static function kilos(?int $grams): string
    {
        return $grams === null ? '' : rtrim(rtrim(intdiv($grams, 1000).'.'.str_pad((string) ($grams % 1000), 3, '0', STR_PAD_LEFT), '0'), '.');
    }
}
