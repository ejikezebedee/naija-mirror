<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopOrder;
use App\Models\StockHold;
use App\Models\StockLevel;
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

    /** The same for holds, places, suppliers and purchases (milestone 08). */
    public static function hasBook(): bool
    {
        return self::ready() && Tables::ready('stock_holds');
    }

    /**
     * What is promised to others of one size: pieces held for people who are paying now, pieces owed to people who paid,
     * and pieces promised for later to people who are paying now. Inside a transaction, lock the product first.
     *
     * @return array{held: int, owed: int, later: int}
     */
    public static function promised(int $product, string $option, ?int $exceptOrder = null): array
    {
        $holds = StockHold::query()->where('product_id', $product)->where('option', $option)->where('until', '>', now())
            ->when($exceptOrder !== null, fn ($q) => $q->where('order_id', '!=', $exceptOrder))->toBase()->selectRaw('SUM(quantity) AS held, SUM(later) AS later')->first();

        return ['held' => (int) ($holds->held ?? 0), 'later' => (int) ($holds->later ?? 0), 'owed' => self::owed($product)[$option] ?? 0];
    }

    /**
     * The same for many products at once, for a page that shows them. Whoever takes pieces locks the product and asks promised().
     *
     * @param  list<int>  $products
     * @return callable(int, ?string): array{held: int, owed: int, later: int} by product and size
     */
    public static function promisedOf(array $products, ?int $exceptOrder = null): callable
    {
        $holds = $owed = [];
        if ($products !== [] && self::hasBook()) {
            $rows = StockHold::query()->whereIn('product_id', $products)->where('until', '>', now())->when($exceptOrder !== null, fn ($q) => $q->where('order_id', '!=', $exceptOrder))->toBase()->get(['product_id', 'option', 'quantity', 'later']);
            foreach ($rows as $row) {
                $holds[$row->product_id][$row->option] = [($holds[$row->product_id][$row->option][0] ?? 0) + (int) $row->quantity, ($holds[$row->product_id][$row->option][1] ?? 0) + (int) $row->later];
            }
            $owed = self::bySize(self::owedRows()->whereIn('i.product_id', $products), 'i.owed');
        }

        return fn (int $product, ?string $option): array => ['held' => $holds[$product][(string) $option][0] ?? 0, 'later' => $holds[$product][(string) $option][1] ?? 0, 'owed' => $owed[$product][(string) $option] ?? 0];
    }

    /** @return array<string, int> pieces paid for that wait for new stock, by size */
    public static function owed(int $product): array
    {
        return self::bySize(self::owedRows()->where('i.product_id', $product), 'i.owed')[$product] ?? [];
    }

    /**
     * Adds up order lines by product and size. Added here and not in the database, where "m" and "M" are one size.
     *
     * @return array<int, array<string, int>>
     */
    public static function bySize(\Illuminate\Database\Query\Builder $rows, string $number): array
    {
        $sums = [];
        foreach ($rows->selectRaw("i.product_id, COALESCE(i.option, '') AS size, SUM({$number}) AS total")->groupByRaw("i.product_id, i.option, HEX(COALESCE(i.option, ''))")->get() as $row) {
            $sums[(int) $row->product_id][(string) $row->size] = ($sums[(int) $row->product_id][(string) $row->size] ?? 0) + (int) $row->total;
        }

        return $sums;
    }

    /**
     * Reads what is owed of many products at once, so a page that lists them asks no more questions while it is drawn.
     *
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    public static function knowOwed(\Illuminate\Support\Collection $products): void
    {
        $posted = $products->filter(fn (Product $p) => $p->isPosted());
        if ($posted->isEmpty() || ! self::hasBook()) {
            return;
        }
        $owed = self::bySize(self::owedRows()->whereIn('i.product_id', $posted->pluck('id')->all()), 'i.owed');
        $posted->each(fn (Product $p) => $p->knowOwed($owed[$p->id] ?? []));
    }

    /** Lines of paid orders whose parcel has not left, or came back from the door. Their pieces are out of the number, but on the shelf. */
    public static function waitingRows(): \Illuminate\Database\Query\Builder
    {
        return DB::table('shop_order_items as i')->join('shop_orders as o', 'o.id', '=', 'i.order_id')->where('o.status', ShopOrder::PAID)->where('o.needs_delivery', true)->whereRaw('i.quantity > i.owed')
            ->where(fn ($q) => $q->whereNull('o.sent_at')->when(Tables::ready('shipment_events'), fn ($q) => $q->orWhereExists(fn ($back) => $back->from('shipments as b')->whereColumn('b.order_id', 'o.id')->where('b.status', 'returned'))));
    }

    /**
     * How many pieces wait on the shelf for a parcel that has not left, by product and size.
     *
     * @param  list<int>  $products
     * @return array<int, array<string, int>>
     */
    public static function waiting(array $products): array
    {
        $rows = self::waitingRows()->whereIn('i.product_id', $products);
        if (! Tables::ready('shipment_events')) {
            return self::bySize($rows, 'i.quantity - i.owed');
        }
        // Those that went back into the stock, or were never needed, do not wait any more. A piece can do that twice, so in between the
        // number may be below zero, which MariaDB refuses for whole numbers without a sign.
        $here = 'CAST(i.quantity AS DECIMAL(12)) - i.owed - i.put_back'.(Tables::ready('shop_return_events') ? ' - i.kept_out' : '');
        // Of an order in several parcels, only the pieces that have not left are still here.
        $gone = DB::table('shipment_items as p')->join('shipments as s', 's.id', '=', 'p.shipment_id')->whereNotNull('s.sent_at')->groupBy('p.order_item_id')
            ->selectRaw("p.order_item_id, SUM(CASE WHEN s.status = 'returned' THEN p.put_back ELSE p.quantity END) - SUM(p.taken) AS pieces, SUM(CASE WHEN s.status IN ('sent', 'undeliverable', 'delivered') THEN p.quantity ELSE 0 END) AS away");
        $here .= ' - COALESCE(g.pieces, 0)';
        // Once all of it had left, only what has to go again is for this buyer: an older parcel can come back after new pieces went.
        $again = 'CAST(i.quantity AS DECIMAL(12))'.(Tables::ready('shop_return_events') ? ' - i.stopped' : '').' - COALESCE(g.away, 0)';

        return array_filter(array_map(array_filter(...), self::bySize($rows->leftJoinSub($gone, 'g', 'g.order_item_id', '=', 'i.id'), "CASE WHEN o.sent_at IS NOT NULL AND $again < $here THEN $again ELSE $here END")));
    }

    public static function owedRows(): \Illuminate\Database\Query\Builder
    {
        return DB::table('shop_order_items as i')->join('shop_orders as o', 'o.id', '=', 'i.order_id')->where('i.owed', '>', 0)->where('o.status', ShopOrder::PAID)->where('o.needs_delivery', true)->whereNull('o.sent_at');
    }

    /**
     * Call it inside the transaction that changed the product, with the product as it is now and its row locked. Nothing
     * may be read without a lock before that in the transaction: MariaDB would then show the sizes as they were earlier.
     *
     * @param  array<string, mixed>  $about  more for the history: place, note, delivery, form (StockMovement)
     */
    public function record(Product $product, string $reason, ?ShopOrder $order = null, ?User $user = null, array $about = []): void
    {
        if (self::ready()) {
            // What people do with the stock counts only together with its history; a sale counts anyway.
            $about === [] ? History::write(fn () => $this->compare($product, $reason, $order, $user, $about)) : $this->compare($product, $reason, $order, $user, $about);
        }
        if (self::hasBook()) {
            $this->fitPlaces($product);
        }
    }

    /** @param  array<string, mixed>  $about */
    private function compare(Product $product, string $reason, ?ShopOrder $order, ?User $user, array $about): void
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
                $this->write($product, $option, $isNew ? 'opening' : $reason, $before, $left, $order, $user, $about);
            }
        }
        foreach ($known->where('active', true) as $variant) {
            $before = $variant->stock;
            $variant->update(['stock' => 0, 'active' => false]);
            $this->write($product, $variant->option, 'removed', $before, 0, $order, $user);
        }
    }

    /**
     * Puts pieces of an order into the stock or takes them out. The order is locked already.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\ShopOrderItem>  $items
     * @param  callable(\App\Models\ShopOrderItem): int  $change
     */
    public function change(ShopOrder $order, \Illuminate\Support\Collection $items, string $reason, callable $change, ?User $user): void
    {
        // Always in the same order, so two orders never wait for each other.
        $products = Product::query()->whereKey($items->pluck('product_id')->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            $left = $product?->options ? $product->options[(string) $item->option] ?? null : $product?->stock;
            if ($product === null || ! $product->hasOption($item->option) || $left === null || ($by = $change($item)) === 0) {
                continue;
            }
            $this->record($product, 'correction');
            $product->setLeft($item->option, max(0, $left + $by));
            $this->record($product, $reason, $order, $user);
        }
    }

    /**
     * Pieces of an order that came back damaged. They are counted as damaged and never as something to sell. The order is locked already.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\ShopOrderItem>  $items
     * @param  callable(\App\Models\ShopOrderItem): int  $many
     */
    public function damaged(ShopOrder $order, \Illuminate\Support\Collection $items, callable $many, ?User $user): void
    {
        $products = Product::query()->whereKey($items->pluck('product_id')->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            if ($product === null || ! $product->hasOption($item->option) || ($by = $many($item)) < 1) {
                continue;
            }
            $this->record($product, 'correction');
            $left = $product->options ? $product->options[(string) $item->option] ?? null : $product->stock;
            $this->write($product, (string) $item->option, 'returned_damaged', $left, $left, $order, $user, ['quantity' => $by]);
            ProductVariant::query()->where('product_id', $product->id)->where('option', (string) $item->option)->increment('damaged', $by);
        }
    }

    /**
     * Damaged pieces somebody refused to take back: they are the buyer's again. The order is locked already.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\ShopOrderItem>  $items
     * @param  callable(\App\Models\ShopOrderItem): int  $many
     */
    public function refusedBack(ShopOrder $order, \Illuminate\Support\Collection $items, callable $many, ?User $user): void
    {
        $products = Product::query()->whereKey($items->pluck('product_id')->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            $size = $product === null ? null : ProductVariant::query()->where('product_id', $product->id)->where('option', (string) $item->option)->lockForUpdate()->first();
            // Somebody may have thrown them away already.
            if ($size === null || ($by = min($many($item), $size->damaged)) < 1) {
                continue;
            }
            $left = $product->options ? $product->options[(string) $item->option] ?? null : $product->stock;
            $this->write($product, (string) $item->option, 'refused_back', $left, $left, $order, $user, ['quantity' => $by]);
            $size->decrement('damaged', $by);
        }
    }

    /** The other places never hold more than there is: what was sold beyond the main place came from them. */
    private function fitPlaces(Product $product): void
    {
        $now = $product->options ?: ['' => $product->stock];
        foreach (StockLevel::query()->where('product_id', $product->id)->where('quantity', '>', 0)->orderBy('id')->lockForUpdate()->get()->groupBy('option') as $option => $levels) {
            $left = array_key_exists($option, $now) ? $now[$option] ?? 0 : 0;
            foreach ($levels as $level) {
                $kept = min($level->quantity, $left);
                $left -= $kept;
                if ($kept !== $level->quantity) {
                    $level->update(['quantity' => $kept]);
                }
            }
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

    /** @param  array<string, mixed>  $about */
    public function write(Product $product, string $option, string $reason, ?int $before, ?int $after, ?ShopOrder $order = null, ?User $user = null, array $about = []): void
    {
        $product->movements()->create(['option' => $option === '' ? null : $option, 'reason' => $reason, 'before' => $before, 'after' => $after,
            'order_id' => $order?->id, 'user_id' => $user?->id] + $about);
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
