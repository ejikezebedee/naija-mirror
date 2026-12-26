<?php

namespace App\Services\Shop\Finance;

use App\Models\PaymentAttempt;
use App\Models\ShopBookNote;
use App\Models\ShopOrder;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Stock;
use App\Services\Shop\Suppliers\Supply;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the books do not know. A number that rests on it is shown as unknown, never as 0.
 *
 * @phpstan-type Gap array{pieces: list<array{id: int, product_id: int|null, label: string, quantity: int, owed: int}>, fee: bool, delivery: bool, dispute: bool}
 * @phpstan-type Counts array{pieces: int, fee: int, delivery: int, purchase: int, lost: int, dispute: int}
 */
final class Missing
{
    public const NOTHING = ['pieces' => 0, 'fee' => 0, 'delivery' => 0, 'purchase' => 0, 'lost' => 0, 'dispute' => 0];

    /** Stands for every currency: nobody knows in which one these pieces were paid. */
    public const ANY = '*';

    /** @return list<int> paid orders that are not in the books although the last run should have written them */
    public function notBooked(): array
    {
        return Books::real()->whereRaw('amount_minor + discount_minor + points_minor > 0')->whereNotIn('id', DB::table('shop_bookings')->where('kind', 'sale')->whereNotNull('order_id')->select('order_id'))
            ->orderBy('id')->pluck('id')->map(fn (mixed $id) => (int) $id)->values()->all();
    }

    /**
     * Costs of these orders that nobody wrote down. An order with everything known is not in the answer.
     *
     * @param  EloquentCollection<int, ShopOrder>  $orders
     * @return array<int, Gap> by order
     */
    public function of(EloquentCollection $orders): array
    {
        $ids = $orders->modelKeys();
        $orders->loadMissing('items.product');
        $lines = $orders->flatMap(fn (ShopOrder $o) => $o->items->modelKeys())->values()->all();
        $pieces = $this->pieces($lines);
        // Also those that were typed a moment ago and are not in the books yet.
        $told = ShopBookNote::query()->where('kind', 'pieces')->whereNull('withdrawn_at')->whereIn('item_id', $lines)->groupBy('item_id')->selectRaw('item_id, SUM(quantity) AS n')->pluck('n', 'item_id');
        $asked = Attempts::ready() ? $this->asked()->whereIn('order_id', $ids)->pluck('order_id') : collect();
        $typed = ShopBookNote::query()->whereIn('order_id', $ids)->whereIn('kind', ['fee', 'delivery'])->whereNull('withdrawn_at')->get(['order_id', 'kind'])->groupBy('kind')->map->pluck('order_id');
        $fees = Attempts::ready() ? PaymentAttempt::query()->whereIn('order_id', $ids)->where('state', PaymentAttempt::PAID)->whereNotNull('fee_minor')->pluck('order_id') : collect();
        $parcels = Parcels::ready() ? DB::table('shipments')->whereIn('order_id', $ids)->whereNotNull('sent_at')->get(['order_id', 'cost_minor'])->groupBy('order_id') : collect();
        $straight = Supply::ready() ? DB::table('supplier_orders')->whereIn('order_id', $ids)->where('ship_to', 'buyer')->whereNotNull('dispatched_at')->pluck('order_id') : collect();
        $gaps = [];
        foreach ($orders as $order) {
            $sent = $parcels->get($order->id, collect());
            // Stopped before anything left, although "sent" has a day then (returns, App\Services\Shop\Shipping\Parcels).
            $stopped = $order->shipping_state === 'stopped';
            $left = ! $stopped && ($order->sent_at !== null || $sent->isNotEmpty());
            $unknown = [];
            // Refunded before anything left: the pieces are still here.
            foreach ($order->needs_delivery && ! $stopped && ($left || $order->status === ShopOrder::PAID) ? $order->items : [] as $item) {
                $open = $item->product?->isPosted() === false ? 0 : ($pieces[$item->id] ?? 0) - (int) ($told[$item->id] ?? 0);
                if ($open > 0) {
                    // Those that were not there when the buyer paid get their cost when they leave.
                    $unknown[] = ['id' => $item->id, 'product_id' => $item->product_id, 'label' => $item->name.($item->option === null ? '' : ', '.$item->option), 'quantity' => $open, 'owed' => min($open, $item->owed ?? 0)];
                }
            }
            $gap = ['pieces' => $unknown, 'fee' => $order->amount_minor > 0 && ! $fees->contains($order->id) && ! ($typed->get('fee')?->contains($order->id) ?? false),
                'delivery' => $order->needs_delivery && $order->pickup === null && $left && ! $straight->contains($order->id) && ! ($typed->get('delivery')?->contains($order->id) ?? false) && ($sent->isEmpty() || $sent->contains(fn (object $p) => $p->cost_minor === null)), 'dispute' => $asked->contains($order->id)];
            if ($unknown !== [] || $gap['fee'] || $gap['delivery'] || $gap['dispute']) {
                $gaps[$order->id] = $gap;
            }
        }

        return $gaps;
    }

    /**
     * How many pieces of these order lines have no cost, without what the owner typed. Pieces that were sent twice count
     * twice; those that never left or came back without a known cost do not count.
     *
     * @param  list<int>  $items
     * @return array<int, int> by order line
     */
    private function pieces(array $items): array
    {
        $more = ! Stock::hasBook() ? collect() : DB::table('shop_cost_parts as c')->leftJoin('stock_movements as m', 'm.id', '=', 'c.movement_id')->whereIn('c.item_id', $items)->groupBy('c.item_id')
            ->selectRaw("c.item_id, SUM(CASE WHEN m.reason IN ('resent', 'spoilt') OR (c.unit_minor IS NULL AND c.quantity < 0) THEN c.quantity ELSE 0 END) AS n")->pluck('n', 'item_id');
        $known = DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->whereIn('l.item_id', $items)->whereIn('l.account', ['goods', 'making'])->where('b.kind', '!=', 'note')->groupBy('l.item_id')->selectRaw('l.item_id, SUM(l.quantity) AS n')->pluck('n', 'item_id');

        return DB::table('shop_order_items')->whereIn('id', $items)->pluck('quantity', 'id')->map(fn (mixed $n, int $id) => (int) $n + (int) ($more[$id] ?? 0) - (int) ($known[$id] ?? 0))->all();
    }

    /**
     * Which of the costs that were typed because they were missing are still needed. The others are known by now from a
     * purchase, a supplier or the workshop, or the pieces were found again.
     *
     * @param  Collection<int, ShopBookNote>  $notes  oldest first
     * @return list<int>
     */
    public function needed(Collection $notes): array
    {
        $open = ['pieces' => $this->pieces($notes->pluck('item_id')->filter()->unique()->values()->all()), 'lost' => array_column($this->lostPieces(), 'quantity', 'id'),
            'purchase_delivery' => Stock::hasBook() ? DB::table('purchases')->whereIn('id', $notes->pluck('purchase_id')->filter()->all())->whereNull('delivery_minor')->pluck('id', 'id')->map(fn () => 1)->all() : []];
        $needed = [];
        foreach ($notes as $note) {
            $about = match ($note->kind) {
                'pieces' => $note->item_id, 'lost' => $note->movement_id, 'purchase_delivery' => $note->purchase_id, default => null,
            };
            $many = $note->kind === 'purchase_delivery' ? 1 : (int) $note->quantity;
            if ($about !== null && ($open[$note->kind][$about] ?? 0) < $many) {
                continue;
            }
            if ($about !== null) {
                $open[$note->kind][$about] = ($open[$note->kind][$about] ?? 0) - $many;
            }
            $needed[] = $note->id;
        }

        return $needed;
    }

    /**
     * Pieces that were lost, used, taken off by hand or arrived damaged, and nobody knows what they cost.
     *
     * @return list<array{id: int, product_id: int|null, quantity: int, currency: string, day: string}> by line of the stock history, newest first
     */
    private function lostPieces(): array
    {
        if (! Stock::hasBook()) {
            return [];
        }
        $lost = [];
        $rows = DB::table('shop_cost_parts as c')->join('stock_movements as m', 'm.id', '=', 'c.movement_id')->whereNull('c.item_id')->whereNull('c.unit_minor')->where('c.quantity', '>', 0)->get(['m.id', 'm.product_id', 'c.quantity', 'c.currency', 'm.created_at'])
            ->merge(DB::table('stock_movements as m')->join('purchase_lines as l', 'l.id', '=', 'm.purchase_line_id')->join('purchases as p', 'p.id', '=', 'l.purchase_id')->where('m.reason', 'arrived_damaged')->whereNull('l.unit_minor')->where('m.quantity', '>', 0)->get(['m.id', 'm.product_id', 'm.quantity', 'p.currency', 'm.created_at']));
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $currency = trim((string) $row->currency) ?: self::ANY;
            $before = $lost[$id] ?? null;
            $lost[$id] = ['id' => $id, 'product_id' => $row->product_id === null ? null : (int) $row->product_id, 'quantity' => (int) $row->quantity + ($before['quantity'] ?? 0), 'currency' => $before === null || $before['currency'] === $currency ? $currency : self::ANY, 'day' => substr((string) $row->created_at, 0, 10)];
        }
        krsort($lost);

        return array_values($lost);
    }

    /** The same without those whose cost was typed. @return list<array{id: int, product_id: int|null, quantity: int, currency: string, day: string}> */
    public function lost(): array
    {
        $told = ShopBookNote::query()->where('kind', 'lost')->whereNull('withdrawn_at')->whereNotNull('movement_id')->groupBy('movement_id')->selectRaw('movement_id, SUM(quantity) AS n')->pluck('n', 'movement_id');

        return array_values(array_filter($this->lostPieces(), fn (array $of) => $of['quantity'] > (int) ($told[$of['id']] ?? 0)));
    }

    /**
     * Purchases that came, and nobody wrote down what their delivery cost.
     *
     * @return list<array{id: int, currency: string, day: string}> newest first
     */
    public function deliveries(): array
    {
        return ! Stock::hasBook() ? [] : DB::table('purchases as p')->join('purchase_lines as l', 'l.purchase_id', '=', 'p.id')->join('stock_movements as m', 'm.purchase_line_id', '=', 'l.id')->whereIn('m.reason', ['received', 'arrived_damaged'])->whereNull('p.delivery_minor')
            ->whereNotIn('p.id', ShopBookNote::query()->where('kind', 'purchase_delivery')->whereNull('withdrawn_at')->whereNotNull('purchase_id')->select('purchase_id'))
            ->groupBy('p.id', 'p.currency')->orderByDesc('p.id')->selectRaw('p.id, p.currency, MIN(m.created_at) AS came')->get()->map(fn (object $p) => ['id' => (int) $p->id, 'currency' => (string) $p->currency, 'day' => substr((string) $p->came, 0, 10)])->values()->all();
    }

    /**
     * How much is not known about these days, by currency: about the orders paid then, and about what came or was lost then.
     *
     * @return array<string, Counts>
     */
    public function counts(Carbon $from, Carbon $to): array
    {
        $counts = [];
        self::paid($from, $to)->chunkById(200, function (EloquentCollection $orders) use (&$counts): void {
            foreach ($this->of($orders) as $id => $gap) {
                $currency = (string) $orders->firstWhere('id', $id)?->currency;
                $counts[$currency] ??= self::NOTHING;
                $counts[$currency]['pieces'] += array_sum(array_column($gap['pieces'], 'quantity'));
                foreach (['fee', 'delivery', 'dispute'] as $what) {
                    $counts[$currency][$what] += (int) $gap[$what];
                }
            }
        });
        $then = fn (array $of): bool => $of['day'] >= $from->toDateString() && $of['day'] <= $to->toDateString();
        foreach (array_filter($this->lost(), $then) as $of) {
            $counts[$of['currency']] ??= self::NOTHING;
            $counts[$of['currency']]['lost'] += $of['quantity'];
        }
        foreach (array_filter($this->deliveries(), $then) as $of) {
            $counts[$of['currency']] ??= self::NOTHING;
            $counts[$of['currency']]['purchase']++;
        }

        return $counts;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<ShopOrder> */
    public static function paid(Carbon $from, Carbon $to): \Illuminate\Database\Eloquent\Builder
    {
        return Books::real()->where('paid_at', '>=', $from->copy()->startOfDay())->where('paid_at', '<', $to->copy()->addDay()->startOfDay());
    }

    /** Payments a buyer's bank questioned, and nobody wrote down yet how it ended. @return Collection<int, PaymentAttempt> */
    public function disputes(): Collection
    {
        return ! Attempts::ready() ? collect() : $this->asked()->with('order')->orderBy('id')->limit(50)->get()->toBase();
    }

    /** @return \Illuminate\Database\Eloquent\Builder<PaymentAttempt> */
    private function asked(): \Illuminate\Database\Eloquent\Builder
    {
        $told = fn (string $kind) => ShopBookNote::query()->where('kind', $kind)->whereNull('withdrawn_at')->whereNotNull('order_id')->select('order_id');

        return PaymentAttempt::query()->whereNotNull('dispute')->whereHas('order', fn ($q) => $q->where('provider', '!=', 'practice'))->whereNotIn('order_id', $told('chargeback'))
            // "The bank took nothing" ends one question. When the bank asks again, it is open again.
            ->where(fn ($q) => $q->where('dispute', 'open')->orWhereNotIn('order_id', $told('dispute_over')));
    }

    /** Purchases that came without the cost of a piece. @return list<int> */
    public function purchases(): array
    {
        return ! Stock::hasBook() ? [] : DB::table('purchases as p')->whereIn('p.status', ['part', 'received', 'closed'])->whereExists(fn ($q) => $q->from('purchase_lines as l')->whereColumn('l.purchase_id', 'p.id')->whereRaw('l.received + l.damaged > 0')->whereNull('l.unit_minor'))
            ->orderByDesc('p.id')->limit(50)->pluck('p.id')->map(fn (mixed $id) => (int) $id)->values()->all();
    }
}
