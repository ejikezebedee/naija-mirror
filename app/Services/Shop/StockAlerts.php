<?php

namespace App\Services\Shop;

use App\Mail\LowStockAlert;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\ShopOffice;
use App\Support\ShopSwitch;
use Illuminate\Support\Facades\Mail;

/** Tells the owner once when a size falls to the number they chose. The site never chooses that number. */
final class StockAlerts
{
    /** @return list<array{product: Product, option: string, left: int}> everything at or below its number now */
    public function low(): array
    {
        $low = [];
        $products = Product::query()->whereNotNull('low_at')->whereNull('archived_at')->whereNull('buy_url')->orderBy('name')->get();
        Stock::knowOwed($products);
        foreach ($products as $product) {
            foreach (array_keys($product->options ?: ['' => 0]) as $option) {
                $left = $product->leftOf((string) $option);
                if ($left !== null && $left <= $product->low_at) {
                    $low[] = ['product' => $product, 'option' => (string) $option, 'left' => $left];
                }
            }
        }

        return $low;
    }

    public function send(): int
    {
        $low = $this->low();
        $known = [];
        $new = [];
        $variants = ProductVariant::query()->whereIn('product_id', array_values(array_unique(array_map(fn (array $line) => $line['product']->id, $low))))->get()->keyBy(fn (ProductVariant $v) => $v->product_id.'|'.$v->option);
        foreach ($low as $line) {
            $variant = $variants->get($line['product']->id.'|'.$line['option']);
            if ($variant === null) {
                continue;
            }
            $known[] = $variant->id;
            if ($variant->low_told_at === null) {
                $new[$variant->id] = $line;
            }
        }
        // Enough again: the next time it falls it is told again.
        ProductVariant::query()->whereNotNull('low_told_at')->whereNotIn('id', $known)->update(['low_told_at' => null]);
        $to = ShopOffice::email();
        if ($new === [] || ! is_string($to) || ! ShopSwitch::LowAlerts->isOn()) {
            return 0;
        }
        Mail::to($to)->send(new LowStockAlert(array_values($new)));
        ProductVariant::query()->whereKey(array_keys($new))->update(['low_told_at' => now()]);

        return count($new);
    }
}
