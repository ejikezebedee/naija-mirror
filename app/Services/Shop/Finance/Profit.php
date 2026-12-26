<?php

namespace App\Services\Shop\Finance;

use App\Models\ShopOrder;
use App\Support\Share;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What is left of each order and of each product, from the same bookings as the figures. An order is counted on the day it was
 * paid, with everything that was booked for it since. A percentage is given only when every cost is known and in one currency.
 *
 * @phpstan-import-type Gap from Missing
 *
 * @phpstan-type OrderRow array{order: ShopOrder, by: array<string, array{net: int, goods: int, selling: int, left: int}>, gap: Gap|null, margin: int|null}
 * @phpstan-type ProductRow array{name: string, by: array<string, array{pieces: int, net: int, goods: int, selling: int, advertising: int, left: int}>, unknown: int, open: int, margin: int|null}
 */
final class Profit
{
    private const NOTHING = ['pieces' => 0, 'net' => 0, 'goods' => 0, 'selling' => 0, 'advertising' => 0, 'left' => 0];

    public function __construct(private readonly Missing $missing) {}

    /** @return list<OrderRow> newest first */
    public function orders(Carbon $from, Carbon $to): array
    {
        $rows = [];
        Missing::paid($from, $to)->chunkById(200, function (EloquentCollection $orders) use (&$rows): void {
            array_push($rows, ...array_values($this->of($orders)));
        });
        usort($rows, fn (array $a, array $b) => [$b['order']->paid_at, $b['order']->id] <=> [$a['order']->paid_at, $a['order']->id]);

        return $rows;
    }

    /**
     * @param  EloquentCollection<int, ShopOrder>  $orders
     * @return array<int, OrderRow> by order
     */
    public function of(EloquentCollection $orders): array
    {
        $gaps = $this->missing->of($orders);
        $sums = $this->sums('b.order_id', $orders->modelKeys());
        $rows = [];
        foreach ($orders as $order) {
            $by = [];
            foreach ($sums[$order->id] ?? [] as $currency => $of) {
                $sum = fn (array $accounts): int => array_sum(array_intersect_key($of, array_flip($accounts)));
                $row = ['net' => -$sum(Accounts::INCOME) - $sum(Accounts::OFF), 'goods' => $sum(Accounts::GOODS), 'selling' => $sum(Accounts::SELLING)];
                $row['left'] = $row['net'] - $row['goods'] - $row['selling'] - $sum(Accounts::RUNNING);
                if (array_filter($row) !== []) {
                    $by[$currency] = $row;
                }
            }
            $gap = $gaps[$order->id] ?? null;
            $rows[$order->id] = ['order' => $order, 'by' => $by, 'gap' => $gap, 'margin' => $gap !== null || count($by) !== 1 ? null : self::margin(reset($by)['left'], reset($by)['net'])];
        }

        return $rows;
    }

    /**
     * Without what buyers paid for the delivery and what the carrier took: those belong to the parcel. Discounts, tax, refunds
     * and fees are shared out by what each product brought.
     *
     * @param  int|null  $only  one product
     * @return array<int, ProductRow> by product, most money left first
     */
    public function products(Carbon $from, Carbon $to, ?int $only = null): array
    {
        $rows = [];
        Missing::paid($from, $to)->when($only !== null, fn ($q) => $q->whereIn('id', DB::table('shop_order_items')->where('product_id', $only)->select('order_id')))->chunkById(200, function (EloquentCollection $orders) use (&$rows): void {
            $gaps = $this->missing->of($orders);
            $all = $this->sums('b.order_id', $orders->modelKeys());
            $own = $this->sums('l.item_id', $orders->flatMap(fn (ShopOrder $o) => $o->items->modelKeys())->all());
            foreach ($orders as $order) {
                $this->share($order, $all[$order->id] ?? [], $own, $gaps[$order->id] ?? null, $rows);
            }
        });
        $rows = $only === null ? $rows : array_intersect_key($rows, [$only => true]);
        foreach (DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->where('l.account', 'advertising')->whereIn('l.product_id', array_keys($rows))->where('b.booked_on', '>=', $from->toDateString())->where('b.booked_on', '<', $to->copy()->addDay()->toDateString())
            ->selectRaw('l.product_id, b.currency, SUM(l.debit_minor) - SUM(l.credit_minor) AS total')->groupBy('l.product_id', 'b.currency')->get() as $ad) {
            $rows[$ad->product_id]['by'][$ad->currency] ??= self::NOTHING;
            $rows[$ad->product_id]['by'][$ad->currency]['advertising'] = (int) $ad->total;
        }
        foreach ($rows as $id => $row) {
            foreach ($row['by'] as $currency => $of) {
                $row['by'][$currency]['left'] = $of['net'] - $of['goods'] - $of['selling'] - $of['advertising'];
            }
            ksort($row['by']);
            $row['margin'] = $row['unknown'] > 0 || $row['open'] > 0 || count($row['by']) !== 1 ? null : self::margin(reset($row['by'])['left'], reset($row['by'])['net']);
            $rows[$id] = $row;
        }
        uasort($rows, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Shares one order out to its products.
     *
     * @param  array<string, array<string, int>>  $all  sums of the order, by currency and account
     * @param  array<int, array<string, array<string, int>>>  $own  the same by line of an order
     * @param  Gap|null  $gap
     * @param  array<int, ProductRow>  $rows
     */
    private function share(ShopOrder $order, array $all, array $own, ?array $gap, array &$rows): void
    {
        $brought = $order->items->mapWithKeys(fn ($i) => [$i->id => $i->unit_minor * $i->quantity])->all();
        $off = Share::out((int) $order->discount_minor + (int) $order->points_minor, $brought);
        // 0 stands for the delivery and the gift wrapping, which take their part of tax, refunds and fees as well.
        $weights = array_map(fn (int $minor, int $less) => max(0, $minor - $less), $brought, $off);
        $weights = array_combine(array_keys($brought), $weights) + [0 => $order->delivery_minor + (int) $order->wrap_minor];
        $unknown = collect($gap['pieces'] ?? [])->pluck('quantity', 'id');
        foreach ($order->items as $item) {
            if ($item->product_id !== null) {
                $row = $rows[$item->product_id] ?? ['name' => $item->product->name ?? $item->name, 'by' => [], 'unknown' => 0, 'open' => 0, 'margin' => null];
                $row['unknown'] += (int) ($unknown[$item->id] ?? 0);
                $row['open'] += (int) (($gap['fee'] ?? false) || ($gap['dispute'] ?? false));
                $row['by'][$order->currency] ??= self::NOTHING;
                $row['by'][$order->currency]['pieces'] += $item->quantity;
                $rows[$item->product_id] = $row;
            }
        }
        foreach ($all as $currency => $of) {
            $sum = fn (array $accounts): int => array_sum(array_intersect_key($of, array_flip($accounts)));
            $parts = ['net' => $sum(['refunds', 'tax_in_sales']), 'goods' => $sum(['supplier_delivery']), 'selling' => $sum(['fees', 'commission', 'packaging', 'returns', 'chargebacks'])];
            foreach ($parts as $key => $minor) {
                $parts[$key] = array_map(fn (int $part) => $minor < 0 ? -$part : $part, Share::out(abs($minor), $weights));
            }
            foreach ($order->items as $item) {
                $goods = ($own[$item->id][$currency]['goods'] ?? 0) + ($own[$item->id][$currency]['making'] ?? 0) + $parts['goods'][$item->id];
                if ($item->product_id === null || ! isset($rows[$item->product_id]) || ($currency !== $order->currency && $goods + $parts['selling'][$item->id] === 0)) {
                    continue;
                }
                $row = $rows[$item->product_id]['by'][$currency] ?? self::NOTHING;
                $row['net'] += ($currency === $order->currency ? $brought[$item->id] - $off[$item->id] : 0) - $parts['net'][$item->id];
                $row['goods'] += $goods;
                $row['selling'] += $parts['selling'][$item->id];
                $rows[$item->product_id]['by'][$currency] = $row;
            }
        }
    }

    /**
     * Debits minus credits.
     *
     * @param  'b.order_id'|'l.item_id'  $by
     * @param  list<int>  $ids
     * @return array<int, array<string, array<string, int>>> by id, currency and account
     */
    private function sums(string $by, array $ids): array
    {
        $sums = [];
        foreach (DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->whereIn($by, $ids)->selectRaw("{$by} AS about, b.currency, l.account, SUM(l.debit_minor) - SUM(l.credit_minor) AS total")
            ->groupBy($by, 'b.currency', 'l.account')->orderBy('b.currency')->get() as $row) {
            $sums[(int) $row->about][$row->currency][$row->account] = (int) $row->total;
        }

        return $sums;
    }

    /** In hundredths of a percent; null when nothing was sold. */
    public static function margin(int $left, int $net): ?int
    {
        return $net <= 0 ? null : intdiv($left * 10000, $net);
    }
}
