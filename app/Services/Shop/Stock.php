<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopOrder;
use App\Models\User;
use App\Support\Tables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps a row and a code for every size, and writes down every change of a stock number.
 *
 * The number that counts is the one on the product (options, stock), which a sale locks. record() compares it with the
 * sizes' rows and writes the difference, so no change can be missed: what nobody recorded is found at night.
 */
final class Stock
{
    /** False between the start of a new release and its database change: the shop then works without history. */
    public static function ready(): bool
    {
        return Tables::ready('stock_movements');
    }

    /**
     * Call it inside the transaction that changed the product, with the product as it is now and its row locked. Nothing
     * may be read without a lock before that in the transaction: MariaDB would then show the sizes as they were earlier.
     */
    public function record(Product $product, string $reason, ?ShopOrder $order = null, ?User $user = null): void
    {
        if (self::ready()) {
            History::write(fn () => $this->compare($product, $reason, $order, $user));
        }
    }

    private function compare(Product $product, string $reason, ?ShopOrder $order, ?User $user): void
    {
        $known = $product->variants()->get()->keyBy('option');
        $now = $product->options ?: ['' => $product->stock];
        $position = 0;
        foreach ($now as $option => $left) {
            $option = (string) $option;
            /** @var ProductVariant|null $variant */
            $variant = $known->pull($option);
            $isNew = $variant === null;
            $variant ??= $product->variants()->make(['option' => $option]);
            $before = $isNew ? null : $variant->stock;
            $variant->fill(['stock' => $left, 'active' => true, 'position' => $position++] + $this->code($product, $option, $variant))->save();
            if ($isNew || $before !== $left) {
                $this->write($product, $option, $isNew ? 'opening' : $reason, $before, $left, $order, $user);
            }
        }
        foreach ($known->where('active', true) as $variant) {
            $before = $variant->stock;
            $variant->update(['stock' => 0, 'active' => false]);
            $this->write($product, $variant->option, 'removed', $before, 0, $order, $user);
        }
    }

    /** Numbers that were changed without record(), for example by an older version of the site. */
    public function check(): void
    {
        if (! self::ready()) {
            return;
        }
        foreach (Product::query()->select('id')->lazyById(100) as $row) {
            DB::transaction(function () use ($row): void {
                $product = Product::query()->whereKey($row->id)->lockForUpdate()->first();
                if ($product !== null) {
                    $this->record($product, 'correction');
                }
            });
        }
    }

    private function write(Product $product, string $option, string $reason, ?int $before, ?int $after, ?ShopOrder $order, ?User $user): void
    {
        $product->movements()->create(['option' => $option === '' ? null : $option, 'reason' => $reason, 'before' => $before, 'after' => $after,
            'order_id' => $order?->id, 'user_id' => $user?->id]);
    }

    /**
     * "TNM-001-XL": the product's code and the size, with a number when another size has that code already. Empty while
     * the owner gave the product no code.
     *
     * @return array{sku: string|null, sku_base: string|null}
     */
    private function code(Product $product, string $option, ProductVariant $variant): array
    {
        if ($product->sku === null) {
            return ['sku' => null, 'sku_base' => null];
        }
        $base = $option === '' ? $product->sku : $product->sku.'-'.(Str::upper(rtrim(substr(Str::slug($option), 0, 40), '-')) ?: 'SIZE');
        if ($variant->sku !== null && $variant->sku_base === $base) {
            return ['sku' => $variant->sku, 'sku_base' => $base];
        }
        for ($code = $base, $n = 2; ProductVariant::query()->where('sku', $code)->when($variant->exists, fn ($q) => $q->whereKeyNot($variant->id))->exists(); $n++) {
            $code = $base.'-'.$n;
        }

        return ['sku' => $code, 'sku_base' => $base];
    }
}
