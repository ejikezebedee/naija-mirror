<?php

namespace App\Services\Shop\Finance;

use App\Models\AffiliateCommission;
use App\Models\AffiliatePayout;
use App\Models\PaymentAttempt;
use App\Models\ProductionJob;
use App\Models\Purchase;
use App\Models\Shipment;
use App\Models\ShopBookNote;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\StockMovement;
use App\Models\SupplierOrder;
use App\Services\Shop\Partners;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Stock;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Share;
use App\Support\ShopSwitch;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns what happened in the shop into bookings. It reads the shop's own records and says what the books must contain for each;
 * the Ledger writes only what is new or different. So it can run as often as somebody likes, and it never stands between a
 * buyer and a payment: it runs afterwards, every hour and once a day for everything.
 */
final class Books
{
    /** The hourly run looks at what changed in these days. */
    private const LATELY = 3;

    /** @var array<string, Entry|null> what the books must say */
    private array $wanted = [];

    private int $written = 0;

    private int $failed = 0;

    private bool $all = false;

    public function __construct(private readonly Ledger $ledger, private readonly PieceCosts $costs, private readonly Missing $missing) {}

    public static function isOn(): bool
    {
        return Ledger::ready() && ShopSwitch::Books->isOn();
    }

    /** @return array{written: int, failed: int} */
    public function run(bool $all): array
    {
        [$this->wanted, $this->written, $this->failed, $this->all] = [[], 0, 0, $all];
        $this->part(function (): void {
            $changed = $this->ledger->locked(fn () => $this->costs->find());
            foreach ($changed['items'] as $id) {
                $this->goods([$id]);
            }
            $this->moved($changed['movements']);
        });
        foreach ([$this->orders(...), $this->payments(...), $this->allGoods(...), $this->purchases(...), $this->suppliers(...), $this->workshop(...), $this->parcels(...), $this->partners(...), $this->notes(...)] as $part) {
            $this->part($part);
        }
        $this->write();

        return ['written' => $this->written, 'failed' => $this->failed];
    }

    /** One part of the shop that cannot be read does not stop the others. */
    private function part(Closure $part): void
    {
        try {
            $part();
        } catch (Throwable $e) {
            report($e);
            $this->failed++;
        }
    }

    private function want(string $source, ?Entry $entry): void
    {
        if (count($this->wanted) >= 400) {
            $this->write();
        }
        $this->wanted[$source] = $entry;
    }

    private function write(): void
    {
        $known = $this->ledger->known(array_map(strval(...), array_keys($this->wanted)));
        foreach ($this->wanted as $source => $entry) {
            if (($known[$source] ?? null) !== ($entry?->isEmpty() === false ? $entry->hash() : null)) {
                $this->part(function () use ($source, $entry): void {
                    $this->written += $this->ledger->settle($source, $entry) ? 1 : 0;
                });
            }
        }
        $this->wanted = [];
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $rows
     * @param  callable(T): void  $each
     */
    private function each(Builder $rows, callable $each, string $changed = 'updated_at'): void
    {
        foreach ($rows->when(! $this->all, fn ($q) => $q->where($changed, '>=', now()->subDays(self::LATELY)))->lazyById(200) as $row) {
            $each($row);
        }
    }

    /** @return Builder<ShopOrder> paid with real money, or with a discount or points */
    public static function real(): Builder
    {
        return ShopOrder::query()->where('provider', '!=', 'practice')->where('status', '!=', ShopOrder::PENDING)->whereNotNull('paid_at');
    }

    private function orders(): void
    {
        $this->each(self::real()->with('items'), function (ShopOrder $order): void {
            $entry = new Entry('sale', self::day($order->paid_at), $order->currency, $order->id);
            $entry->debit('paystack', $order->amount_minor)->debit('discounts', (int) $order->discount_minor)->debit('points', (int) $order->points_minor);
            $sold = $order->items->sum(fn ($item) => $item->unit_minor * $item->quantity);
            foreach ($sold === $order->items_minor ? $order->items : [] as $item) {
                $entry->credit('sales', $item->unit_minor * $item->quantity, $item->id, $item->product_id);
            }
            $entry->credit('sales', $sold === $order->items_minor ? 0 : $order->items_minor)->credit('delivery_income', $order->delivery_minor)->credit('wrap_income', (int) $order->wrap_minor)
                ->debit('tax_in_sales', (int) $order->tax_minor)->credit('tax', (int) $order->tax_minor);
            $this->want('sale:'.$order->id, $entry->isEmpty() ? null : $entry);
            // Refunded before refunds had their own records.
            if ($order->status === ShopOrder::REFUNDED && $order->amount_minor > 0 && ! (Attempts::ready() && $order->refunds()->where('state', ShopRefund::DONE)->where('extra', false)->exists())) {
                $this->want('refund-order:'.$order->id, self::back($order, self::day($order->refunded_at ?? $order->paid_at), $order->amount_minor, (int) $order->tax_minor));
            } else {
                $this->want('refund-order:'.$order->id, null);
            }
        });
    }

    private static function back(ShopOrder $order, string $day, int $amount, int $tax): Entry
    {
        return (new Entry('refund', $day, $order->currency, $order->id))->debit('refunds', $amount)->credit('paystack', $amount)->debit('tax', $tax)->credit('tax_in_sales', $tax);
    }

    /**
     * The part of the order's tax in each refund. Together they are never more than the tax of the order.
     *
     * @param  Collection<int, ShopRefund>  $refunds
     * @return array<int, int> by refund
     */
    public static function taxBack(ShopOrder $order, Collection $refunds): array
    {
        $tax = [];
        $given = $before = 0;
        foreach ($refunds->where('state', ShopRefund::DONE)->where('extra', false)->sortBy([['done_at', 'asc'], ['id', 'asc']]) as $refund) {
            $given = min($order->amount_minor, $given + $refund->amount_minor);
            $now = Share::part((int) $order->tax_minor, $given, $order->amount_minor);
            $tax[$refund->id] = $now - $before;
            $before = $now;
        }

        return $tax;
    }

    private function payments(): void
    {
        if (! Attempts::ready()) {
            return;
        }
        $real = fn ($q) => $q->where('provider', '!=', 'practice');
        $this->each(PaymentAttempt::query()->whereHas('order', $real)->whereIn('state', [PaymentAttempt::PAID, PaymentAttempt::EXTRA])->with('order'), function (PaymentAttempt $try): void {
            $day = self::day($try->paid_at ?? $try->order->paid_at ?? $try->updated_at);
            $this->want('fee:'.$try->id, (new Entry('fee', $day, $try->currency, $try->order_id))->debit('fees', (int) $try->fee_minor)->credit('paystack', (int) $try->fee_minor));
            $this->want('twice:'.$try->id, $try->state !== PaymentAttempt::EXTRA ? null : (new Entry('twice', $day, $try->currency, $try->order_id))->debit('paystack', $try->amount_minor)->credit('buyers_due', $try->amount_minor));
        });
        $this->each(ShopRefund::query()->whereHas('order', $real)->where('state', ShopRefund::DONE)->with('order.refunds'), function (ShopRefund $refund): void {
            $day = self::day($refund->done_at ?? $refund->updated_at);
            $this->want('refund:'.$refund->id, $refund->extra ? (new Entry('refund', $day, $refund->currency, $refund->order_id))->debit('buyers_due', $refund->amount_minor)->credit('paystack', $refund->amount_minor)
                : self::back($refund->order, $day, $refund->amount_minor, self::taxBack($refund->order, $refund->order->refunds)[$refund->id] ?? 0));
        });
    }

    /** Also what is in the books and has no costs any more. */
    private function allGoods(): void
    {
        if ($this->all && Stock::hasBook()) {
            $ids = fn (string $column, string ...$kinds) => DB::table('shop_cost_parts')->whereNotNull($column)->distinct()->pluck($column)
                ->merge(DB::table('shop_bookings')->where(fn ($q) => array_map(fn (string $kind) => $q->orWhere('source', 'like', $kind.':%'), $kinds))->pluck('source')->map(fn (mixed $source) => explode(':', (string) $source)[1]))
                ->map(fn (mixed $id) => (int) $id)->unique()->sort()->values()->chunk(200);
            foreach ($ids('item_id', 'goods') as $items) {
                $this->goods($items->values()->all());
            }
            foreach ($ids('movement_id', 'sent', 'back', 'lost', 'found') as $moves) {
                $this->moved($moves->values()->all());
            }
        }
    }

    /** What the pieces of these order lines cost, taken from the shelf. @param  list<int>  $ids */
    private function goods(array $ids): void
    {
        $parts = DB::table('shop_cost_parts')->whereIn('item_id', $ids)->whereNull('movement_id')->get()->groupBy('item_id');
        $items = DB::table('shop_order_items as i')->join('shop_orders as o', 'o.id', '=', 'i.order_id')->whereIn('i.id', $ids)->get(['i.id', 'i.product_id', 'i.order_id', 'o.paid_at']);
        foreach ($items as $item) {
            $sums = PieceCosts::sums($parts->get($item->id, collect()));
            // A currency that is no longer in it has to leave the books as well.
            foreach (array_keys(\App\Support\Money::CURRENCIES) as $currency) {
                $sum = $sums[$currency] ?? null;
                $this->want('goods:'.$item->id.':'.$currency, $sum === null ? null : (new Entry('goods', substr((string) $item->paid_at, 0, 10), $currency, (int) $item->order_id))
                    ->debit('goods', $sum['minor'], (int) $item->id, $item->product_id === null ? null : (int) $item->product_id, $sum['pieces'])->credit('stock', $sum['minor']));
            }
        }
    }

    /** Pieces that left later or a second time, came back to the shelf, or left it without a buyer. @param  list<int>  $ids */
    private function moved(array $ids): void
    {
        $parts = DB::table('shop_cost_parts')->whereIn('movement_id', $ids)->get()->groupBy('movement_id');
        foreach (StockMovement::query()->whereKey($ids)->get() as $move) {
            $by = (int) $move->after - (int) $move->before;
            $kind = $move->order_id !== null ? ($by < 0 ? 'sent' : 'back') : ($by < 0 ? 'lost' : 'found');
            $lines = $parts->get($move->id, collect())->groupBy('item_id')->map(PieceCosts::sums(...));
            foreach (array_keys(\App\Support\Money::CURRENCIES) as $currency) {
                $entry = new Entry($kind === 'sent' ? 'goods' : $kind, self::day($move->created_at), $currency, $move->order_id);
                foreach ($lines as $item => $sums) {
                    $sum = $sums[$currency] ?? ['minor' => 0, 'pieces' => null];
                    $item = (int) $item ?: null;
                    match ($kind) {
                        'sent' => $entry->debit('goods', $sum['minor'], $item, $move->product_id, $sum['pieces'])->credit('stock', $sum['minor']),
                        'back' => $entry->debit('stock', $sum['minor'])->credit('goods', $sum['minor'], $item, $move->product_id),
                        'lost' => $entry->debit('lost_stock', $sum['minor'], null, $move->product_id)->credit('stock', $sum['minor']),
                        'found' => $entry->debit('stock', $sum['minor'])->credit('lost_stock', $sum['minor'], null, $move->product_id),
                    };
                }
                $this->want($kind.':'.$move->id.':'.$currency, $entry);
            }
        }
    }

    private function purchases(): void
    {
        if (! Stock::hasBook()) {
            return;
        }
        $came = [];
        foreach (DB::table('stock_movements as m')->join('purchase_lines as l', 'l.id', '=', 'm.purchase_line_id')->join('purchases as p', 'p.id', '=', 'l.purchase_id')->whereIn('m.reason', ['received', 'arrived_damaged'])
            ->when(! $this->all, fn ($q) => $q->where('m.created_at', '>=', now()->subDays(self::LATELY)))->orderBy('m.id')->get(['m.id', 'm.reason', 'm.quantity', 'm.created_at', 'm.product_id', 'l.unit_minor', 'l.purchase_id', 'p.currency']) as $row) {
            $came[(int) $row->purchase_id] = true;
            $cost = (int) $row->quantity * (int) $row->unit_minor;
            $this->want('received:'.$row->id, (new Entry('received', substr((string) $row->created_at, 0, 10), $row->currency))->debit($row->reason === 'received' ? 'stock' : 'lost_stock', $cost, null, $row->product_id === null ? null : (int) $row->product_id)->credit('payable', $cost));
        }
        foreach (Purchase::query()->whereKey(array_keys($came))->where('delivery_minor', '>', 0)->get() as $purchase) {
            $first = DB::table('stock_movements')->whereIn('purchase_line_id', $purchase->lines()->select('id'))->min('created_at');
            $this->want('purchase-delivery:'.$purchase->id, (new Entry('purchase_delivery', substr((string) $first, 0, 10), $purchase->currency))->debit('supplier_delivery', (int) $purchase->delivery_minor)->credit('payable', (int) $purchase->delivery_minor));
        }
    }

    private function suppliers(): void
    {
        if (! Supply::ready()) {
            return;
        }
        $this->each(SupplierOrder::query()->whereHas('order', fn ($q) => $q->where('provider', '!=', 'practice'))->with('lines')->whereNotNull('approved_at'), function (SupplierOrder $s): void {
            // The supplier's bill counts instead of the costs that were agreed, also for an order that was cancelled.
            $counts = in_array($s->status, SupplierOrder::SHOWN, true) || $s->invoice_minor !== null;
            $total = $counts ? $s->invoice_minor ?? $s->costs() : 0;
            $parts = Share::out($total, [...$s->lines->map(fn ($l) => (int) $l->unit_minor * $l->quantity)->all(), (int) $s->delivery_minor]);
            $entry = new Entry('supplier', self::day($s->sent_at ?? $s->invoice_on ?? $s->approved_at), $s->currency, $s->order_id);
            foreach ($s->lines->values() as $i => $line) {
                $entry->debit('goods', $parts[$i], $line->item_id, $line->product_id, $line->again_of === null ? $line->quantity : null);
            }
            $this->want('supplier:'.$s->id, $counts ? $entry->debit('supplier_delivery', (int) end($parts))->credit('payable', $total) : null);
            $this->want('supplier-paid:'.$s->id, $counts && $s->paid_on !== null ? (new Entry('supplier_paid', self::day($s->paid_on), $s->currency, $s->order_id))->debit('payable', $total)->credit('bank', $total) : null);
        });
    }

    /** Finished jobs in the owner's own workshop, also those that went wrong. What stands on a supplier order is counted there. */
    private function workshop(): void
    {
        if (Supply::ready()) {
            $this->each(ProductionJob::query()->whereNull('supplier_order_id')->where(fn ($q) => $q->whereNull('order_id')->orWhereHas('order', fn ($o) => $o->where('provider', '!=', 'practice'))), function (ProductionJob $job): void {
                $this->want('making:'.$job->id, $job->cost_minor === null || $job->currency === null || ! in_array($job->status, ['made', 'checked', 'failed'], true) ? null : (new Entry('making', self::day($job->made_at ?? $job->created_at), $job->currency, $job->order_id))
                    ->debit('making', $job->cost_minor, $job->item_id, $job->product_id, $job->kind === 'order' && $job->status !== 'failed' ? $job->quantity : null)->credit('bank', $job->cost_minor));
            });
        }
    }

    private function parcels(): void
    {
        if (Parcels::ready()) {
            $this->each(Shipment::query()->whereNotNull('sent_at')->whereHas('order', fn ($q) => $q->where('provider', '!=', 'practice')), function (Shipment $parcel): void {
                $this->want('parcel:'.$parcel->id, $parcel->cost_minor === null || $parcel->cost_currency === null ? null
                    : (new Entry('parcel', self::day($parcel->sent_at), $parcel->cost_currency, $parcel->order_id))->debit('delivery_cost', $parcel->cost_minor)->credit('bank', $parcel->cost_minor));
            });
        }
    }

    private function partners(): void
    {
        if (! Partners::ready()) {
            return;
        }
        $this->each(AffiliateCommission::query()->whereHas('order', fn ($q) => $q->where('provider', '!=', 'practice')), function (AffiliateCommission $c): void {
            $counts = in_array($c->status, [AffiliateCommission::WAITING, AffiliateCommission::APPROVED, AffiliateCommission::PAID], true);
            $this->want('commission:'.$c->id, $counts ? (new Entry('commission', self::day($c->created_at), $c->currency, $c->order_id))->debit('commission', $c->amount_minor)->credit('commission_due', $c->amount_minor) : null);
        });
        $this->each(AffiliatePayout::query(), function (AffiliatePayout $p): void {
            $this->want('partner-paid:'.$p->id, (new Entry('partner_paid', self::day($p->paid_on), $p->currency))->debit('commission_due', $p->amount_minor)->credit('bank', $p->amount_minor));
        }, 'created_at');
    }

    private function notes(): void
    {
        $this->each(ShopBookNote::query()->whereNotIn('kind', ShopBookNote::GAPS), fn (ShopBookNote $note) => $this->note($note, $note->withdrawn_at === null));
        // A cost that was typed because it was missing counts only while the shop's own records do not say it. They are asked
        // after everything above is in the books.
        $this->write();
        $gaps = ShopBookNote::query()->whereIn('kind', ShopBookNote::GAPS)->orderBy('id')->get();
        $counts = array_flip($this->missing->needed($gaps->whereNull('withdrawn_at')));
        foreach ($gaps as $note) {
            $this->note($note, isset($counts[$note->id]));
        }
    }

    private function note(ShopBookNote $note, bool $counts): void
    {
        [, $to, $from] = ShopBookNote::KINDS[$note->kind];
        $this->want('note:'.$note->id, ! $counts ? null : (new Entry('note', self::day($note->day), $note->currency, $note->order_id, $note->user_id))->debit($to, $note->amount_minor, $note->item_id, $note->product_id, $note->quantity)->credit($from, $note->amount_minor));
    }

    private static function day(?\Carbon\CarbonInterface $moment): string
    {
        return ($moment ?? now())->copy()->utc()->toDateString();
    }
}
