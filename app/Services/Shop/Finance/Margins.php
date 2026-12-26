<?php

namespace App\Services\Shop\Finance;

use App\Models\Product;
use App\Models\Setting;
use App\Services\Shop\Stock;
use App\Services\Shop\Suppliers\Supply;
use App\Support\ShopSwitch;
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
     * @return Today
     */
    public function today(Product $product): array
    {
        $today = [];
        foreach ($this->costs($product->id) as $currency => $cost) {
            $price = $product->isPosted() ? $product->priceIn($currency) : null;
            if ($price !== null && $price > 0) {
                $today[$currency] = ['price' => $price, 'cost' => $cost, 'margin' => intdiv(($price - $cost) * 10000, $price)];
            }
        }

        return $today;
    }

    /** The newest purchase of each size, the dearest size counts; without a purchase, what a supplier asks. @return array<string, int> by currency */
    private function costs(int $product): array
    {
        if (! Stock::hasBook()) {
            return [];
        }
        $seen = $costs = [];
        foreach (DB::table('purchase_lines as l')->join('purchases as p', 'p.id', '=', 'l.purchase_id')->where('l.product_id', $product)->where('p.status', '!=', 'draft')->whereNotNull('l.unit_minor')->orderByDesc('p.ordered_at')->orderByDesc('l.id')->get(['l.option', 'l.unit_minor', 'p.currency']) as $line) {
            if (! isset($seen[$line->option])) {
                $seen[$line->option] = true;
                $costs[$line->currency] = max($costs[$line->currency] ?? 0, (int) $line->unit_minor);
            }
        }
        if ($costs === [] && Supply::ready()) {
            foreach (DB::table('supplier_products')->where('product_id', $product)->whereNotNull('cost_minor')->whereNotNull('currency')->get(['cost_minor', 'currency']) as $asked) {
                $costs[$asked->currency] = max($costs[$asked->currency] ?? 0, (int) $asked->cost_minor);
            }
        }

        return $costs;
    }

    /**
     * Products that lose money or earn less than the lowest margin: by their real sales, or by today's price.
     *
     * @return array<int, Warning> by product
     */
    public function warnings(?Product $only = null): array
    {
        if (! self::isOn()) {
            return [];
        }
        $sold = $this->profit->products(now('UTC')->subDays(self::DAYS), now('UTC'), $only?->id);
        $warnings = [];
        foreach ($only === null ? Product::query()->whereNull('archived_at')->orderBy('name')->get() : [$only] as $product) {
            $lowest = self::lowest($product->id);
            $under = fn (?int $margin): bool => $margin !== null && ($margin < 0 || ($lowest !== null && $margin < $lowest));
            $margin = $sold[$product->id]['margin'] ?? null;
            $today = array_filter($this->today($product), fn (array $now) => $under($now['margin']));
            if ($under($margin) || $today !== []) {
                $warnings[$product->id] = ['name' => $product->name, 'margin' => $under($margin) ? $margin : null, 'lowest' => $lowest, 'today' => $today];
            }
        }

        return $warnings;
    }
}
