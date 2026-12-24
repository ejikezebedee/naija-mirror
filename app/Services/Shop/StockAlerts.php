<?php

namespace App\Services\Shop;

use App\Mail\LowStockAlert;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Support\ShopSwitch;
use Illuminate\Support\Facades\Mail;

/** Tells the owner once when a size falls to the number they chose. The site never chooses that number. */
final class StockAlerts
{
    /** @return list<array{product: Product, option: string, left: int}> everything at or below its number now */
    public function low(): array
    {
        $low = [];
        foreach (Product::query()->whereNotNull('low_at')->whereNull('archived_at')->whereNull('buy_url')->orderBy('name')->get() as $product) {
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
        foreach ($low as $line) {
            $variant = ProductVariant::query()->where('product_id', $line['product']->id)->where('option', $line['option'])->first();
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
        $to = Setting::get('shop.notify_email') ?? Setting::get('notifications.enquiries_email');
        if ($new === [] || ! is_string($to) || ! ShopSwitch::LowAlerts->isOn()) {
            return 0;
        }
        Mail::to($to)->send(new LowStockAlert(array_values($new)));
        ProductVariant::query()->whereKey(array_keys($new))->update(['low_told_at' => now()]);

        return count($new);
    }
}
