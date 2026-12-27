<?php

namespace App\Services\Shop\Finance;

use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Services\Shop\Stock;
use App\Services\Shop\Suppliers\Supply;
use App\Support\ShopSwitch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Says which products earn less than the owner wants. It names what is so and never a price: prices are the owner's alone.
 * All percentages are in hundredths of a percent.
 *
 * @phpstan-type Today array<string, array{price: int, cost: int, margin: int}>
 * @phpstan-type Warning array{name: string, margin: int|null, lowest: int|null, today: Today}
 */
final class Margins
{
    /** Sales of these days are looked at. */
    public const DAYS = 365;

    /** Carts larger than this, on top of what a discount asks for, are not worked out. */
    private const MOST_PIECES = 1000;

    public function __construct(private readonly Profit $profit) {}

    /** What the owner typed for this product, else for all; null = nothing typed. */
    public static function lowest(int $product): ?int
    {
        $own = Setting::get('shop.margin.products', []);
        $lowest = (is_array($own) ? $own[$product] ?? null : null) ?? Setting::get('shop.margin.lowest');

        return $lowest === null ? null : (int) $lowest;
    }

    public static function isOn(): bool
    {
        return Books::isOn() && ShopSwitch::Margins->isOn();
    }

    /**
     * Today's price against what one piece cost last, before tax, fees and delivery. Only in the currency of that cost.
     *
     * @param  array<string, int>|null  $costs  when they were asked for many products at once
     * @return Today
     */
    public function today(Product $product, ?array $costs = null): array
    {
        $today = [];
        foreach ($costs ?? $this->costs([$product->id])[$product->id] ?? [] as $currency => $cost) {
            $price = $product->isPosted() ? $product->priceIn($currency) : null;
            if ($price !== null && $price > 0) {
                $today[$currency] = ['price' => $price, 'cost' => $cost, 'margin' => intdiv(($price - $cost) * 10000, $price)];
            }
        }

        return $today;
    }

    /**
     * The newest purchase of each size, the dearest size counts; without a purchase, what a supplier asks.
     *
     * @param  list<int>  $products
     * @return array<int, array<string, int>> by product and currency
     */
    private function costs(array $products): array
    {
        if ($products === [] || ! Stock::hasBook()) {
            return [];
        }
        $seen = $costs = [];
        foreach (DB::table('purchase_lines as l')->join('purchases as p', 'p.id', '=', 'l.purchase_id')->whereIn('l.product_id', $products)->where('p.status', '!=', 'draft')->whereNotNull('l.unit_minor')->orderByDesc('p.ordered_at')->orderByDesc('l.id')->get(['l.product_id', 'l.option', 'l.unit_minor', 'p.currency']) as $line) {
            if (! isset($seen[$line->product_id][$line->option])) {
                $seen[$line->product_id][$line->option] = true;
                $costs[$line->product_id][$line->currency] = max($costs[$line->product_id][$line->currency] ?? 0, (int) $line->unit_minor);
            }
        }
        $never = array_values(array_diff($products, array_keys($costs)));
        if ($never !== [] && Supply::ready()) {
            foreach (DB::table('supplier_products')->whereIn('product_id', $never)->whereNotNull('cost_minor')->whereNotNull('currency')->get(['product_id', 'cost_minor', 'currency']) as $asked) {
                $costs[$asked->product_id][$asked->currency] = max($costs[$asked->product_id][$asked->currency] ?? 0, (int) $asked->cost_minor);
            }
        }

        return $costs;
    }

    /**
     * Products that lose money or earn less than the lowest margin: by their real sales, or by today's price.
     * What the sales of a year left is kept for an hour, or until something about them changes. Prices, costs and the lowest
     * margin are read each time, so no warning stays after the owner put it right.
     *
     * @return array<int, Warning> by product
     */
    public function warnings(?Product $only = null): array
    {
        if (! self::isOn()) {
            return [];
        }
        [$from, $to] = [now('UTC')->subDays(self::DAYS), now('UTC')];
        $margins = fn (): array => array_map(fn (array $row) => $row['margin'], $this->profit->products($from, $to, $only?->id));
        $sold = $only !== null ? $margins() : Cache::remember('shop.margins:'.Missing::mark($from, $to), now()->addHour(), $margins);
        $products = $only === null ? Product::query()->whereNull('archived_at')->orderBy('name')->get() : new Collection([$only]);
        $costs = $this->costs($products->modelKeys());
        $warnings = [];
        foreach ($products as $product) {
            $lowest = self::lowest($product->id);
            $under = fn (?int $margin): bool => $margin !== null && ($margin < 0 || ($lowest !== null && $margin < $lowest));
            $margin = $sold[$product->id] ?? null;
            $today = array_filter($this->today($product, $costs[$product->id] ?? []), fn (array $now) => $under($now['margin']));
            if ($under($margin) || $today !== []) {
                $warnings[$product->id] = ['name' => $product->name, 'margin' => $under($margin) ? $margin : null, 'lowest' => $lowest, 'today' => $today];
            }
        }

        return $warnings;
    }

    /**
     * The products this discount would sell below the lowest margin the owner typed for them, today: somebody buys only this product,
     * in the numbers of pieces where a cart pays least, also together with others that may count with it. Only where the cost of a
     * piece is known, in the currency of that cost, and before tax, fees and delivery like today().
     *
     * @return list<string> their names
     */
    public function soldBelow(ShopDiscount $discount): array
    {
        if (! self::isOn() || ! $discount->active || $discount->kind === 'delivery' || $discount->ends_at?->isPast() === true) {
            return [];
        }
        $products = Product::query()->whereNull('archived_at')->orderBy('name')->get()->filter(fn (Product $product) => self::lowest($product->id) !== null && $discount->isFor($product));
        $costs = $this->costs(array_values($products->modelKeys()));
        $carts = $this->together($discount);
        $below = [];
        foreach ($products as $product) {
            foreach ($this->today($product, $costs[$product->id] ?? []) as $currency => $now) {
                if (! self::counts($discount, $product, $currency)) {
                    continue;
                }
                foreach ($carts as $others) {
                    $others = array_values(array_filter($others, fn (ShopDiscount $one) => self::counts($one, $product, $currency)));
                    if (self::isBelow($discount, $others, $currency, $now['price'], $now['cost'], (int) self::lowest($product->id))) {
                        $below[] = $product->name;
                        continue 3;
                    }
                }
            }
        }

        return $below;
    }

    /**
     * The others that one cart may count together with this one. A cart goes to one part of the world and takes one code.
     *
     * @return list<list<ShopDiscount>>
     */
    private function together(ShopDiscount $discount): array
    {
        if (! $discount->stacks) {
            return [[]];
        }
        $others = ShopDiscount::query()->on()->where('stacks', true)->where('kind', '!=', 'delivery')->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->when($discount->exists, fn ($q) => $q->whereKeyNot($discount->id))->orderBy('id')->get();
        $carts = [];
        foreach ($discount->zone === null ? [ShopDiscount::HOME, ShopDiscount::ABROAD] : [$discount->zone] as $zone) {
            $here = $others->filter(fn (ShopDiscount $one) => $one->zone === null || $one->zone === $zone);
            $free = array_values($here->whereNull('code')->all());
            $carts[] = $free;
            foreach ($discount->code === null ? $here->whereNotNull('code') : [] as $code) {
                $carts[] = [...$free, $code];
            }
        }

        return $carts;
    }

    private static function counts(ShopDiscount $one, Product $product, string $currency): bool
    {
        return $one->isFor($product) && ($one->minimum === null || isset($one->minimum[$currency])) && ($one->kind !== 'amount' || isset($one->amounts[$currency]));
    }

    /** The fewest pieces of this price that it counts for. */
    private static function from(ShopDiscount $one, string $currency, int $price): int
    {
        return max(1, (int) $one->min_pieces, self::group($one), (int) ceil(($one->minimum[$currency] ?? 0) / $price));
    }

    /** "Buy 2, get 1" counts for every three pieces; the others for each piece. */
    private static function group(ShopDiscount $one): int
    {
        return $one->kind === 'buy_get' ? max(1, (int) $one->buy_pieces + (int) $one->get_pieces) : 1;
    }

    private static function common(int $a, int $b): int
    {
        return $b === 0 ? $a : self::common($b, $a % $b);
    }

    /**
     * A cart pays least per piece where one more discount begins to count, or where the next group of "buy some, get some" is full.
     * In between only the full price of more pieces is added. Two groups of different size are full together at a common multiple.
     *
     * @param  list<ShopDiscount>  $others
     */
    private static function isBelow(ShopDiscount $discount, array $others, string $currency, int $price, int $cost, int $lowest): bool
    {
        $set = [$discount, ...$others];
        $least = self::from($discount, $currency, $price);
        $groups = array_unique(array_map(self::group(...), $set));
        $together = 1;
        foreach ($groups as $group) {
            $together = min(self::MOST_PIECES, intdiv($together, self::common($together, $group)) * $group);
        }
        $carts = [];
        foreach ($set as $one) {
            $from = max($least, self::from($one, $currency, $price));
            foreach ($groups as $group) {
                for ($pieces = (int) ceil($from / $group) * $group, $last = $from + ($group === 1 ? 0 : $together); $pieces <= $last; $pieces += $group) {
                    $carts[$pieces] = true;
                }
            }
        }
        foreach (array_keys($carts) as $pieces) {
            $full = $price * $pieces;
            $off = 0;
            foreach ($set as $one) {
                $off += $pieces < self::from($one, $currency, $price) ? 0 : match ($one->kind) {
                    'percent' => intdiv($full * min(100, (int) $one->percent), 100),
                    'amount' => $one->amounts[$currency] ?? 0,
                    'buy_get' => intdiv(intdiv($pieces, self::group($one)) * (int) $one->get_pieces * $price * min(100, $one->percent ?? 100), 100),
                    default => 0,
                };
            }
            $paid = max(0, $full - $off);
            if (($paid - $cost * $pieces) * 10000 < $lowest * $paid) {
                return true;
            }
        }

        return false;
    }
}
