<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Returns\Returns;
use App\Support\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The shop's figures for some days (UTC), counted from its orders. Practice payments never count, and money is kept apart by
 * currency: this site has no exchange rate that is true for the owner's bank.
 */
final class ShopFigures
{
    /** A parcel not sent after this many days is shown as late. */
    public const LATE_DAYS = 3;

    /** A size with this many left or fewer is shown as running out. */
    public const LOW = 3;

    /**
     * The money and the number of orders.
     *
     * @return array{sales: array<string, int>, refunds: array<string, int>, net: array<string, int>, average: array<string, int>, orders: int}
     */
    public function totals(Carbon $from, Carbon $to): array
    {
        [$start, $end] = [$from->copy()->startOfDay(), $to->copy()->addDay()->startOfDay()];
        $sales = $this->money($this->paid($start, $end), 'amount_minor');
        $refunds = $this->refunds($start, $end);
        $counts = $this->paid($start, $end)->selectRaw('currency, COUNT(*) AS total')->groupBy('currency')->pluck('total', 'currency');
        $net = $average = [];
        foreach ($sales as $currency => $sum) {
            $average[$currency] = intdiv($sum, max(1, (int) $counts[$currency]));
        }
        foreach ($sales + $refunds as $currency => $any) {
            $net[$currency] = ($sales[$currency] ?? 0) - ($refunds[$currency] ?? 0);
        }
        ksort($net);

        return ['sales' => $sales, 'refunds' => $refunds, 'net' => $net, 'average' => $average, 'orders' => (int) $counts->sum()];
    }

    /** Everything about these days. @return array<string, mixed> */
    public function between(Carbon $from, Carbon $to): array
    {
        [$start, $end] = [$from->copy()->startOfDay(), $to->copy()->addDay()->startOfDay()];
        $buyers = $this->paid($start, $end)->distinct()->count('email_hash');
        $before = $this->real()->where('amount_minor', '>', 0)->where('paid_at', '<', $start)->select('email_hash');
        $returning = $this->paid($start, $end)->whereIn('email_hash', $before)->distinct()->count('email_hash');

        return $this->totals($from, $to) + [
            'delivery' => $this->money($this->paid($start, $end), 'delivery_minor'),
            'off' => Shop::keepsMore() ? $this->money($this->settled($start, $end), 'discount_minor') : [],
            'tax' => Shop::keepsMore() ? $this->money($this->paid($start, $end), 'tax_minor') : [],
            // Not the new pieces for a return: nobody ordered those.
            'free' => $this->settled($start, $end)->where('amount_minor', 0)->when(Returns::ready(), fn ($q) => $q->whereNotIn('id', DB::table('shop_returns')->whereNotNull('new_order_id')->select('new_order_id')))->count(),
            'pieces' => (int) $this->items($start, $end)->sum('i.quantity'),
            'newBuyers' => $buyers - $returning, 'returningBuyers' => $returning,
            'products' => $this->products($start, $end),
            'days' => $this->days($start, $end),
            'payFailed' => Stock::ready() ? $this->real()->where('status', ShopOrder::PENDING)->whereIn('id', DB::table('shop_order_events')->where('event', 'pay_failed')->where('created_at', '>=', $start)->where('created_at', '<', $end)->select('order_id'))->count() : 0,
        ];
    }

    /** What one buyer has brought since the shop opened, money given back taken off. @return array<string, int> by currency */
    public function perBuyer(): array
    {
        $bought = fn () => $this->real()->whereIn('status', [ShopOrder::PAID, ShopOrder::REFUNDED])->where('amount_minor', '>', 0);
        $kept = $this->money($bought()->where('status', ShopOrder::PAID), 'amount_minor');
        foreach (Attempts::ready() ? $this->givenBack()->where('o.status', ShopOrder::PAID)->pluck('total', 'currency') : [] as $currency => $sum) {
            $kept[$currency] = ($kept[$currency] ?? 0) - (int) $sum;
        }
        $buyers = $bought()->selectRaw('currency, COUNT(DISTINCT email_hash) AS total')->groupBy('currency')->pluck('total', 'currency');
        $each = [];
        foreach ($kept as $currency => $sum) {
            $each[$currency] = intdiv($sum, max(1, (int) $buyers[$currency]));
        }

        return $each;
    }

    /** Only the sums, for the main dashboard. @return array<string, int> by currency */
    public function sales(Carbon $from, Carbon $to): array
    {
        return $this->money($this->paid($from->copy()->startOfDay(), $to->copy()->addDay()->startOfDay()), 'amount_minor');
    }

    /** @return list<int> products paid for since then and not refunded, most pieces first */
    public function mostSold(Carbon $since): array
    {
        return DB::table('shop_order_items as i')->joinSub($this->real()->where('status', ShopOrder::PAID)->where('amount_minor', '>', 0)->where('paid_at', '>=', $since)->select('id'), 'o', 'o.id', '=', 'i.order_id')
            ->whereNotNull('i.product_id')->groupBy('i.product_id')->orderByRaw('SUM(i.quantity) DESC')->orderBy('i.product_id')->pluck('i.product_id')->map(fn (mixed $id) => (int) $id)->values()->all();
    }

    /**
     * Products in the same paid orders as this one, most buyers first.
     *
     * @return list<int> only those at least $least people bought: one buyer's taste is no advice
     */
    public function boughtWith(int $product, int $least = 3): array
    {
        return DB::table('shop_order_items as i')->joinSub($this->real()->where('status', ShopOrder::PAID)->where('amount_minor', '>', 0)->select('id', 'email_hash'), 'o', 'o.id', '=', 'i.order_id')
            ->join('shop_order_items as mine', fn ($on) => $on->on('mine.order_id', '=', 'i.order_id')->where('mine.product_id', $product))
            ->whereNotNull('i.product_id')->where('i.product_id', '!=', $product)->groupBy('i.product_id')->havingRaw('COUNT(DISTINCT o.email_hash) >= '.$least)
            ->orderByRaw('COUNT(DISTINCT o.email_hash) DESC')->orderBy('i.product_id')->pluck('i.product_id')->map(fn (mixed $id) => (int) $id)->values()->all();
    }

    /** What waits for somebody now, whatever days were chosen. @return array<string, mixed> */
    public function todo(): array
    {
        $waiting = fn () => $this->real()->where('status', ShopOrder::PAID)->where('needs_delivery', true)->whereNull('sent_at');
        $free = fn () => $waiting()->when(OrderDesk::isOn(), fn ($q) => $q->whereNull('held_at'));
        $low = [];
        $products = Product::query()->where('published', true)->orderBy('name')->get();
        Stock::knowOwed($products);
        foreach ($products as $product) {
            foreach ($product->buy_url ? [] : ($product->options ?: ['' => $product->stock]) as $size => $left) {
                $left = $left === null ? null : $product->leftOf((string) $size);
                if ($left !== null && $left <= ($product->low_at ?? self::LOW)) {
                    $low[] = ['id' => $product->id, 'text' => $product->name.($size === '' ? '' : ', '.$size).': '.($left === 0 ? 'sold out' : $left.' left')];
                }
            }
        }

        return [
            'toSend' => $free()->count(),
            'late' => $free()->where('paid_at', '<', now()->subDays(self::LATE_DAYS))->count(),
            'oversold' => $waiting()->where('oversold', true)->count(),
            // Orders never paid are deleted after 30 days, so this is about the last month.
            'unfinished' => $this->real()->where('status', ShopOrder::PENDING)->where('created_at', '<', now()->subDay())->count(),
            'low' => $low,
        ];
    }

    /**
     * Money given back on these days, whole or in part. An order refunded before refunds had their own records counts whole.
     *
     * @return array<string, int> by currency
     */
    private function refunds(Carbon $start, Carbon $end): array
    {
        $whole = $this->real()->where('status', ShopOrder::REFUNDED)->where('refunded_at', '>=', $start)->where('refunded_at', '<', $end);
        if (! Attempts::ready()) {
            return $this->money($whole, 'amount_minor');
        }
        $refunds = $this->money($whole->whereDoesntHave('refunds', fn ($q) => $q->where('state', ShopRefund::DONE)->where('extra', false)), 'amount_minor');
        foreach ($this->givenBack()->where('r.done_at', '>=', $start)->where('r.done_at', '<', $end)->pluck('total', 'currency') as $currency => $sum) {
            $refunds[$currency] = ($refunds[$currency] ?? 0) + (int) $sum;
        }
        ksort($refunds);

        return $refunds;
    }

    /** By currency. A payment that came twice was never counted as a sale, so giving it back is not counted either. */
    private function givenBack(): \Illuminate\Database\Query\Builder
    {
        return DB::table('shop_refunds as r')->join('shop_orders as o', 'o.id', '=', 'r.order_id')->where('o.provider', '!=', 'practice')->where('r.state', ShopRefund::DONE)->where('r.extra', false)
            ->selectRaw('r.currency, SUM(r.amount_minor) AS total')->groupBy('r.currency');
    }

    /** @return Builder<ShopOrder> */
    private function real(): Builder
    {
        return ShopOrder::query()->where('provider', '!=', 'practice');
    }

    /** Paid on these days, also when the money went back later: that is counted as a refund on its own day. @return Builder<ShopOrder> */
    private function paid(Carbon $start, Carbon $end): Builder
    {
        return $this->settled($start, $end)->where('amount_minor', '>', 0);
    }

    /** The same, with free downloads. @return Builder<ShopOrder> */
    private function settled(Carbon $start, Carbon $end): Builder
    {
        return $this->real()->where('status', '!=', ShopOrder::PENDING)->where('paid_at', '>=', $start)->where('paid_at', '<', $end);
    }

    /**
     * @param  Builder<ShopOrder>  $orders
     * @param  'amount_minor'|'delivery_minor'|'discount_minor'|'tax_minor'  $column
     * @return array<string, int> by currency
     */
    private function money(Builder $orders, string $column): array
    {
        return array_map('intval', $orders->where($column, '>', 0)->selectRaw("currency, SUM($column) AS total")->groupBy('currency')->orderBy('currency')->pluck('total', 'currency')->all());
    }

    private function items(Carbon $start, Carbon $end): \Illuminate\Database\Query\Builder
    {
        return DB::table('shop_order_items as i')->joinSub($this->paid($start, $end)->select(['id', 'currency']), 'o', 'o.id', '=', 'i.order_id');
    }

    /** @return list<array{name: string, pieces: int, by: array<string, int>, sales: array<string, int>}> what sold most, by pieces */
    private function products(Carbon $start, Carbon $end): array
    {
        $products = [];
        foreach ($this->items($start, $end)->selectRaw('i.name, o.currency, SUM(i.quantity) AS pieces, SUM(i.quantity * i.unit_minor) AS total')->groupBy('i.name', 'o.currency')->orderBy('i.name')->orderBy('o.currency')->get() as $row) {
            $products[$row->name] ??= ['name' => (string) $row->name, 'pieces' => 0, 'by' => [], 'sales' => []];
            $products[$row->name]['pieces'] += (int) $row->pieces;
            $products[$row->name]['by'][$row->currency] = (int) $row->pieces;
            $products[$row->name]['sales'][$row->currency] = (int) $row->total;
        }
        usort($products, fn (array $a, array $b) => $b['pieces'] <=> $a['pieces']);

        return $products;
    }

    /** Where parcels went. Addresses are encrypted, so they are read one by one; after 13 months they are gone. @return array<string, int> */
    public function countries(Carbon $from, Carbon $to): array
    {
        [$start, $end] = [$from->copy()->startOfDay(), $to->copy()->addDay()->startOfDay()];
        $countries = [];
        foreach ($this->paid($start, $end)->whereNotNull('delivery')->select(['id', 'delivery'])->lazyById(500) as $order) {
            $name = (string) \Locale::getDisplayRegion('-'.($order->delivery['country'] ?? ''), 'en');
            $countries[$name] = ($countries[$name] ?? 0) + 1;
        }
        arsort($countries);

        return $countries;
    }

    /** @return array<string, int> orders on each day, also the days without one */
    private function days(Carbon $start, Carbon $end): array
    {
        $sold = $this->paid($start, $end)->selectRaw('DATE(paid_at) AS day, COUNT(*) AS total')->groupBy('day')->pluck('total', 'day');
        $days = [];
        for ($day = $start->copy(); $day->lt($end); $day->addDay()) {
            $days[$day->toDateString()] = (int) ($sold[$day->toDateString()] ?? 0);
        }

        return $days;
    }
}
