<?php

namespace App\Services\Shop\Legal;

use App\Models\Product;
use App\Models\ProductLabel;
use App\Models\ProductPriceStep;
use App\Models\ShopDiscount;
use App\Support\Money;
use App\Support\Tables;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Remembers every price a product was on show for. When the owner wants to say that a price went down, buyers read the lowest
 * price of the 30 days before (PAngV § 11, docs/commerce/COMPLIANCE.md, C-03). It comes from this history and from nowhere else;
 * when the history does not know it, nothing is said.
 */
final class PriceMemory
{
    public const DAYS = 30;

    public static function ready(): bool
    {
        return Tables::ready('product_price_steps');
    }

    /** Writes down the prices of now, when they are others than before. */
    public static function note(Product $product): void
    {
        if (! self::ready()) {
            return;
        }
        $prices = $product->published && $product->archived_at === null ? $product->prices() : null;
        $prices === null ?: ksort($prices);
        $last = ProductPriceStep::query()->where('product_id', $product->id)->latest('id')->first();
        if ($last === null || $last->prices !== $prices) {
            ProductPriceStep::query()->create(['product_id' => $product->id, 'prices' => $prices]);
        }
    }

    /** The lowest price of the 30 days before it went down, in this currency; null when nothing may be said. */
    public static function before(Product $product, string $currency): ?int
    {
        return $product->said()?->show_reduced && self::ready() ? self::look($product, $currency)['lowest'] : null;
    }

    /**
     * Why buyers do not read that the price went down, in words for the owner; or what they read.
     *
     * @return list<string>
     */
    public static function explain(Product $product): array
    {
        return array_map(function (string $currency) use ($product): string {
            $look = self::look($product, $currency);

            return (Money::WORLD[$currency] ?? $currency).': '.($look['lowest'] === null ? $look['why'] : 'buyers read that the lowest price in the 30 days before was '.Money::label($look['lowest'], $currency).'.');
        }, array_keys($product->prices()));
    }

    /** @return array{lowest: int|null, why: string} */
    private static function look(Product $product, string $currency): array
    {
        $no = fn (string $why) => ['lowest' => null, 'why' => $why];
        $price = $product->priceIn($currency);
        $steps = ProductPriceStep::query()->where('product_id', $product->id)->orderBy('id')->get();
        if ($price === null || $steps->isEmpty() || ($steps->last()->prices[$currency] ?? null) !== $price) {
            return $no('it is not on show with this price.');
        }
        // Since when it costs what it costs now, without a break.
        $since = $steps->last()->created_at;
        foreach ($steps->reverse() as $step) {
            if (($step->prices[$currency] ?? null) !== $price) {
                break;
            }
            $since = $step->created_at;
        }
        if ($since->lt(now()->subDays(self::DAYS))) {
            return $no('this price is older than '.self::DAYS.' days, so it is the usual price now.');
        }
        $from = $since->copy()->subDays(self::DAYS);
        $was = $steps->filter(fn (ProductPriceStep $s) => $s->created_at->lt($since) && isset($s->prices[$currency]))->last()?->prices[$currency];
        if ($was === null || $was <= $price) {
            return $no('the price did not go down.');
        }
        // A product that is older than its history had prices nobody wrote down.
        $first = $steps->first()->created_at;
        if ($first->gt($from) && $product->created_at?->lt($first->copy()->subMinutes(5))) {
            return $no('the site remembers prices only since '.$first->format('j F Y').'. It can say this for a price that goes down after '.$first->copy()->addDays(self::DAYS)->format('j F Y').'.');
        }
        if (self::discounted($product, $from, $since)) {
            return $no('a discount without a code made it cheaper in those 30 days, so the lowest price is not sure.');
        }
        $lowest = self::lowest($steps, $currency, $from, $since);

        return $lowest === null || $lowest <= $price ? $no('it cost the same or less at some time in the '.self::DAYS.' days before.') : ['lowest' => $lowest, 'why' => ''];
    }

    /** @param  Collection<int, ProductPriceStep>  $steps */
    private static function lowest(Collection $steps, string $currency, Carbon $from, Carbon $until): ?int
    {
        $lowest = null;
        foreach ($steps->values() as $i => $step) {
            $ends = $steps->values()->get($i + 1)->created_at ?? $until;
            if ($step->created_at->lt($until) && $ends->gt($from) && isset($step->prices[$currency])) {
                $lowest = min($lowest ?? PHP_INT_MAX, $step->prices[$currency]);
            }
        }

        return $lowest;
    }

    private static function discounted(Product $product, Carbon $from, Carbon $until): bool
    {
        return ShopDiscount::ready() && ShopDiscount::query()->whereNull('code')->where('kind', '!=', 'delivery')->get()->contains(fn (ShopDiscount $one) => $one->isFor($product)
            && ($one->starts_at ?? $one->created_at)?->lt($until) !== false && ($one->ends_at ?? ($one->active ? null : $one->updated_at))?->gt($from) !== false);
    }
}
