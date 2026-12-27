<?php

namespace App\Services\Shop\Suppliers;

use App\Models\ProductionJob;
use App\Models\Purchase;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\Shipping\Parcels;
use App\Support\Money;
use App\Support\ShopSwitch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Orders at suppliers for what a customer bought. One customer's order can be split over several suppliers.
 *
 * Every change first locks the customer's order. So no piece is ordered twice, and nothing is approved or sent after a refund.
 * Nothing goes out by itself: one step approves, and another one sends.
 */
final class SupplierOrders
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Who could deliver a line: first those who have it, in the owner's order, then every other supplier in use.
     *
     * @return list<array{supplier: Supplier, offer: SupplierProduct|null}>
     */
    public function choices(ShopOrderItem $item): array
    {
        $offers = $item->product_id === null ? collect() : SupplierProduct::query()->where('product_id', $item->product_id)->where('option', (string) $item->option)->get()->keyBy('supplier_id');

        return Supplier::query()->usable()->orderBy('name')->get()->map(fn (Supplier $s) => ['supplier' => $s, 'offer' => $offers->get($s->id)])
            ->sortBy(fn (array $c) => [$c['offer'] === null ? 1 : 0, $c['offer']->turn ?? 255])->values()->all();
    }

    /**
     * Pieces of each line that nobody has yet: no supplier, and not the own workshop. Refused and cancelled orders hold none,
     * and pieces made again are not new ones.
     *
     * @param  Collection<int, ShopOrderItem>  $items
     * @return array<int, int>
     */
    public function free(Collection $items): array
    {
        $here = ProductionJob::query()->whereIn('item_id', $items->pluck('id'))->where('kind', 'order')->whereNull('supplier_id')->where('status', '!=', 'cancelled')
            ->groupBy('item_id')->selectRaw('item_id, SUM(quantity) AS pieces')->pluck('pieces', 'item_id');
        $taken = SupplierOrderLine::query()->whereIn('item_id', $items->pluck('id'))->whereNull('again_of')->whereHas('supplierOrder', fn ($q) => $q->whereNotIn('status', SupplierOrder::ENDED))
            ->groupBy('item_id')->selectRaw('item_id, SUM(quantity) AS pieces')->pluck('pieces', 'item_id');
        // A piece in a parcel is there already. It may be one that a supplier or the workshop made, so the larger number counts, not both.
        $packed = ! Parcels::ready() ? collect() : ShipmentItem::query()->whereIn('order_item_id', $items->pluck('id'))->whereIn('shipment_id', Shipment::query()->whereIn('status', Shipment::HOLDS)->select('id'))
            ->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity) AS pieces')->pluck('pieces', 'order_item_id');

        return $items->mapWithKeys(fn (ShopOrderItem $item) => [$item->id => max(0, $item->quantity - max((int) ($taken[$item->id] ?? 0) + (int) ($here[$item->id] ?? 0), (int) ($packed[$item->id] ?? 0)))])->all();
    }

    /** A file is never ordered from a supplier. */
    public static function canBeSupplied(ShopOrder $order, ShopOrderItem $item): bool
    {
        return $order->needs_delivery && ($item->product === null || $item->product->isPosted());
    }

    /**
     * Writes the choice down, one order for each supplier. They wait for approval.
     *
     * @param  array<int, array{supplier: int, quantity: int}>  $chosen  by line
     * @return list<SupplierOrder>
     */
    public function split(ShopOrder $order, array $chosen, string $form, User $user): array
    {
        if ($chosen === []) {
            throw self::refuse('lines', 'Choose a supplier for at least one product.');
        }

        return DB::transaction(function () use ($order, $chosen, $form, $user): array {
            $locked = $this->lock($order->id);
            if (! $locked->toSend()) {
                throw self::refuse('lines', 'This order does not wait for a parcel any more.');
            }
            // The same form pressed twice.
            if (SupplierOrderLine::query()->where('form', $form)->exists()) {
                return [];
            }
            $items = $locked->items()->with('product')->get()->filter(fn (ShopOrderItem $item) => isset($chosen[$item->id]) && self::canBeSupplied($locked, $item))->keyBy('id');
            $free = $this->free($items);
            $suppliers = Supplier::query()->usable()->whereKey(array_column($chosen, 'supplier'))->get()->keyBy('id');
            $made = [];
            foreach ($chosen as $id => ['supplier' => $to, 'quantity' => $quantity]) {
                [$item, $supplier] = [$items->get($id), $suppliers->get($to)];
                if ($item === null || $supplier === null) {
                    throw self::refuse('lines', 'Choose a supplier you use now.');
                }
                if ($quantity < 1 || $quantity > $free[$id]) {
                    throw self::refuse('lines', $item->name.': '.($free[$id] === 0 ? 'all pieces are ordered or made here already.' : 'write 1 to '.$free[$id].'. More would be ordered twice.'));
                }
                $offer = SupplierProduct::query()->where(['supplier_id' => $to, 'product_id' => $item->product_id, 'option' => (string) $item->option])->first();
                $target = $made[$to] ??= $this->draftFor($locked, $supplier, $offer->currency ?? $locked->currency, $user);
                $target->lines()->create(['item_id' => $item->id, 'product_id' => $item->product_id, 'option' => (string) $item->option, 'name' => $item->name, 'sku' => $item->sku, 'their_code' => $offer?->code, 'quantity' => $quantity, 'form' => $form,
                    // A cost in another currency is not converted: the owner writes it.
                    'unit_minor' => $offer !== null && $offer->currency === $target->currency ? $offer->cost_minor : null]);
            }
            foreach ($made as $one) {
                $this->audit->record('shop.supplier_order_made', $one, ['supplier' => $one->supplier->name]);
            }

            return array_values($made);
        }, 3);
    }

    private function draftFor(ShopOrder $order, Supplier $supplier, string $currency, User $user): SupplierOrder
    {
        $draft = SupplierOrder::query()->where(['order_id' => $order->id, 'supplier_id' => $supplier->id, 'status' => 'draft'])->first();
        if ($draft === null) {
            $draft = SupplierOrder::query()->create(['order_id' => $order->id, 'supplier_id' => $supplier->id, 'currency' => $currency, 'user_id' => $user->id]);
            Supply::note($draft, 'made', $user);
        }

        return $draft;
    }

    /**
     * Bad pieces a supplier makes again go on a draft of their own: they see it after somebody approved and sent it.
     * The caller holds the lock on the customer's order. The cost stays empty; 0 means they do it for free.
     */
    public function remake(ProductionJob $job, ShopOrder $order, int $quantity, User $user): SupplierOrder
    {
        $supplier = $job->supplier;
        if ($supplier === null || ! $supplier->isUsable()) {
            throw self::refuse('quantity', 'You do not use this supplier now.');
        }
        if (! $order->toSend()) {
            throw self::refuse('quantity', 'The customer’s order was sent already, so nothing more can be ordered for it.');
        }
        $old = SupplierOrderLine::query()->where(['supplier_order_id' => $job->supplier_order_id, 'item_id' => $job->item_id])->first();
        $draft = $this->draftFor($order, $supplier, $job->supplierOrder->currency ?? $order->currency, $user);
        $draft->lines()->create(['item_id' => $job->item_id, 'product_id' => $job->product_id, 'option' => $job->option, 'name' => $job->name, 'sku' => $job->sku, 'their_code' => $old?->their_code, 'quantity' => $quantity, 'again_of' => $job->id]);
        $this->audit->record('shop.supplier_order_made', $draft, ['supplier' => $supplier->name, 'again' => $job->number()]);

        return $draft;
    }

    /**
     * Costs, delivery and the note, while it is a draft.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int|null>  $costs  by line
     */
    public function change(SupplierOrder $order, array $data, array $costs, User $user): void
    {
        $this->move($order, ['draft'], function (SupplierOrder $now) use ($data, $costs, $user): void {
            $now->update($data);
            foreach ($now->lines as $line) {
                $line->update(['unit_minor' => $costs[$line->id] ?? null]);
            }
            Supply::note($now, 'changed', $user);
        });
    }

    /** Takes one line out, and its production job; the last one takes the draft with it. True when the draft is gone. */
    public function dropLine(SupplierOrder $order, int $line, User $user): bool
    {
        return $this->move($order, ['draft'], function (SupplierOrder $now) use ($line, $user): bool {
            $gone = $now->lines()->whereKey($line)->first();
            if ($gone !== null) {
                $gone->delete();
                $this->fitJobs($now, $gone, $user);
            }
            if ($now->lines()->exists()) {
                return false;
            }
            $this->endJobs($now, $user);
            $now->delete();

            return true;
        });
    }

    /** The supplier makes no more pieces than are still on their order. */
    private function fitJobs(SupplierOrder $order, SupplierOrderLine $gone, User $user): void
    {
        $left = (int) $order->lines()->where(['item_id' => $gone->item_id, 'again_of' => $gone->again_of])->sum('quantity');
        $jobs = $order->jobs()->where(['item_id' => $gone->item_id, 'again_of' => $gone->again_of])->where('status', '!=', 'cancelled')->get();
        $over = (int) $jobs->sum('quantity') - $left;
        foreach ($jobs->whereIn('status', ProductionJob::OPEN)->sortByDesc('id') as $job) {
            if ($over <= 0) {
                break;
            }
            $less = min($over, $job->quantity);
            $over -= $less;
            $less === $job->quantity ? $job->update(['status' => 'cancelled']) : $job->update(['quantity' => $job->quantity - $less]);
            Supply::note($job, $job->status === 'cancelled' ? 'cancelled' : 'changed', $user, $less.' taken out of the supplier order '.$order->number());
        }
    }

    /** Somebody with the right says: this may cost money. */
    public function approve(SupplierOrder $order, bool $sure, User $user): void
    {
        $this->move($order, ['draft'], function (SupplierOrder $now) use ($sure, $user): void {
            $this->mustBeWanted($now);
            if ($now->lacksCosts()) {
                throw self::refuse('costs', 'Write down what each piece and the delivery cost first. Write 0 for what is free.');
            }
            if (! Gate::forUser($user)->allows('shop.settings')) {
                $this->mustBeWithinLimit($now);
            }
            $earned = $now->earned();
            if (! $sure && ($earned === null || $now->costs() > $earned)) {
                throw self::refuse('sure', $earned === null ? 'The buyer paid in another currency, so the site cannot see whether you lose money. Tick the box if you want to go on.'
                    : 'This costs you more than the buyer paid for it. Tick the box if you want to go on.');
            }
            $now->update(['status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now()]);
            Supply::note($now, 'approved', $user, $now->money($now->costs()));
            $this->audit->record('shop.supplier_order_approved', $now, ['cost' => $now->costs(), 'currency' => $now->currency]);
        });
    }

    /** The owner's own yes is needed unless he set a limit, and all supplier orders of the customer's order together are within it. */
    private function mustBeWithinLimit(SupplierOrder $now): void
    {
        $limit = Supply::limit($now->currency);
        if ($limit === null) {
            throw self::refuse('costs', 'There is no limit for '.$now->currency.', so only an owner or administrator can approve this.');
        }
        // The customer's order is locked, so two approvals cannot pass side by side.
        $others = SupplierOrder::query()->with('lines')->where(['order_id' => $now->order_id, 'currency' => $now->currency])->whereKeyNot($now->id)->whereIn('status', ['approved', ...SupplierOrder::SHOWN])->get();
        if ($now->costs() + (int) $others->sum(fn (SupplierOrder $o) => max($o->costs(), (int) $o->invoice_minor)) > $limit) {
            throw self::refuse('costs', 'All supplier orders for this customer’s order together cost more than '.Money::label($limit, $now->currency).'. Ask the owner to approve it.');
        }
    }

    /** Back to a draft, before the supplier has it. */
    public function reopen(SupplierOrder $order, User $user): void
    {
        $this->move($order, ['approved'], function (SupplierOrder $now) use ($user): void {
            $now->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null]);
            Supply::note($now, 'reopened', $user);
            $this->audit->record('shop.supplier_order_reopened', $now);
        });
    }

    /** By hand this only writes down that the person has sent it, and shows it to the supplier's own people. */
    public function send(SupplierOrder $order, User $user): void
    {
        $this->move($order, ['approved'], function (SupplierOrder $now) use ($user): void {
            $this->mustBeWanted($now);
            $channel = Channels::of($now->supplier->channel);
            if ($channel->needs() !== null) {
                throw self::refuse('channel', 'This way of sending is not connected. Choose “By hand” on the supplier’s page.');
            }
            $now->update(['status' => 'sent', 'sent_at' => now()]);
            Supply::note($now, 'sent', $user);
            $this->audit->record('shop.supplier_order_sent', $now, ['supplier' => $now->supplier->name, 'to_buyer' => $now->ship_to === 'buyer']);
            $channel->send($now);
        });
    }

    /** @param  array{expected_on?: string|null, their_number?: string|null}  $data */
    public function confirm(SupplierOrder $order, array $data, User $user): void
    {
        $this->move($order, ['sent', 'confirmed'], function (SupplierOrder $now) use ($data, $user): void {
            // Whoever sent it before they read that can still say so: see dispatch().
            if ($now->order->isOff()) {
                throw self::refuse('order', 'This order is no longer wanted. Please do not send anything.');
            }
            $now->update(['status' => 'confirmed', 'confirmed_at' => $now->confirmed_at ?? now(), 'expected_on' => $data['expected_on'] ?? null, 'their_number' => $data['their_number'] ?? null]
                // A new day is watched anew.
                + (($data['expected_on'] ?? null) === $now->expected_on?->toDateString() ? [] : ['late_told_at' => null]));
            Supply::note($now, 'confirmed', $user, $now->expected_on === null ? null : 'Expected '.$now->expected_on->format('j M Y'));
        });
    }

    public function dispatch(SupplierOrder $order, ?string $tracking, User $user): void
    {
        $this->move($order, ['sent', 'confirmed', 'dispatched'], function (SupplierOrder $now) use ($tracking, $user): void {
            $now->update(['status' => 'dispatched', 'dispatched_at' => $now->dispatched_at ?? now(), 'tracking' => $tracking]);
            Supply::note($now, 'dispatched', $user, $tracking);
        });
    }

    /** All pieces are here, or with the buyer when it went straight to them. */
    public function arrived(SupplierOrder $order, User $user): void
    {
        $this->move($order, SupplierOrder::RUNNING, function (SupplierOrder $now) use ($user): void {
            $now->update(['status' => 'arrived', 'arrived_at' => now()]);
            Supply::note($now, 'arrived', $user);
        });
    }

    /** The supplier cannot do it. Its pieces are free for another supplier. */
    public function refused(SupplierOrder $order, string $why, User $user): void
    {
        $this->end($order, ['sent', 'confirmed'], 'refused', $why, $user);
    }

    public function cancel(SupplierOrder $order, ?string $why, User $user): void
    {
        $this->end($order, ['draft', 'approved', 'sent', 'confirmed'], 'cancelled', $why, $user);
        $this->audit->record('shop.supplier_order_cancelled', $order);
    }

    /** @param  list<string>  $from */
    private function end(SupplierOrder $order, array $from, string $status, ?string $why, User $user): void
    {
        $this->move($order, $from, function (SupplierOrder $now) use ($status, $why, $user): void {
            $now->update(['status' => $status, 'ended_at' => now(), 'ended_note' => $why]);
            Supply::note($now, $status, $user, $why);
            $this->endJobs($now, $user);
        });
    }

    private function endJobs(SupplierOrder $order, ?User $user): void
    {
        foreach ($order->jobs()->whereIn('status', ProductionJob::OPEN)->get() as $job) {
            $job->update(['status' => 'cancelled']);
            Supply::note($job, 'cancelled', $user, 'The supplier order '.$order->number().' ended');
        }
    }

    /** @param  array<string, mixed>  $data */
    public function invoice(SupplierOrder $order, array $data, User $user): void
    {
        $this->move($order, ['approved', ...SupplierOrder::SHOWN, 'cancelled'], function (SupplierOrder $now) use ($data, $user): void {
            $now->update($data);
            Supply::note($now, 'invoice', $user);
            $this->audit->record('shop.supplier_invoice', $now, ['paid' => $now->paid_on?->toDateString()]);
        });
    }

    public function problem(SupplierOrder $order, string $what, User $user): void
    {
        $this->move($order, [...SupplierOrder::SHOWN, ...SupplierOrder::ENDED], function (SupplierOrder $now) use ($what, $user): void {
            $now->update(['problem' => $what, 'problem_at' => now(), 'problem_solved_at' => null]);
            Supply::note($now, 'problem', $user, $what);
        });
    }

    public function solved(SupplierOrder $order, string $how, User $user): void
    {
        $this->move($order, array_keys(SupplierOrder::STATUSES), function (SupplierOrder $now) use ($how, $user): void {
            abort_unless($now->problem_at !== null && $now->problem_solved_at === null, 409);
            $now->update(['problem_solved_at' => now()]);
            Supply::note($now, 'solved', $user, $how);
        });
    }

    /**
     * What is approved and not paid yet, by currency: money the owner still needs. A bill counts instead of the costs.
     *
     * @return array<string, int>
     */
    public function toPay(): array
    {
        $open = [];
        SupplierOrder::query()->with('lines')->whereIn('status', ['approved', ...SupplierOrder::SHOWN])->whereNull('paid_on')->lazyById(200)->each(function (SupplierOrder $o) use (&$open): void {
            $open[$o->currency] = ($open[$o->currency] ?? 0) + ($o->invoice_minor ?? $o->costs());
        });
        ksort($open);

        return $open;
    }

    /**
     * What suppliers really did, counted from what is written down here. Nothing is guessed: null means nothing to count yet.
     *
     * @return array{sent: int, refused: int, arrived: int, days: float|null, promised: int, on_time: int, good: int, bad: int, came: int, damaged: int, problems: int}
     */
    public function record(Supplier $supplier): array
    {
        $orders = SupplierOrder::query()->where('supplier_id', $supplier->id)->whereNotNull('sent_at')->toBase()->get(['status', 'sent_at', 'arrived_at', 'expected_on', 'problem_at']);
        $arrived = $orders->where('status', 'arrived')->whereNotNull('arrived_at');
        $promised = $arrived->whereNotNull('expected_on');
        $made = ProductionJob::query()->where('supplier_id', $supplier->id)->whereNotNull('checked_at')->toBase()->selectRaw('SUM(good) AS good, SUM(bad) AS bad')->first();
        $bought = DB::table('purchase_lines')->whereIn('purchase_id', Purchase::query()->where('supplier_id', $supplier->id)->select('id'))->selectRaw('SUM(received) AS came, SUM(damaged) AS damaged')->first();

        return ['sent' => $orders->count(), 'refused' => $orders->where('status', 'refused')->count(), 'arrived' => $arrived->count(),
            'days' => $arrived->isEmpty() ? null : round((float) $arrived->avg(fn (object $o) => (strtotime($o->arrived_at) - strtotime($o->sent_at)) / 86400), 1),
            'promised' => $promised->count(), 'on_time' => $promised->filter(fn (object $o) => substr($o->arrived_at, 0, 10) <= substr($o->expected_on, 0, 10))->count(),
            'good' => (int) $made?->good, 'bad' => (int) $made?->bad, 'came' => (int) $bought?->came, 'damaged' => (int) $bought?->damaged, 'problems' => $orders->whereNotNull('problem_at')->count()];
    }

    /** Paid and not sent, the supplier in use, and the owner's yes for parcels straight to the buyer. */
    private function mustBeWanted(SupplierOrder $now): void
    {
        if (! $now->order->toSend()) {
            throw self::refuse('order', 'The customer’s order was refunded or sent already. Cancel this supplier order.');
        }
        OrderDesk::mustBeFree($now->order);
        if (! $now->supplier->isUsable()) {
            throw self::refuse('supplier', 'You do not use this supplier now. Choose another one.');
        }
        if ($now->ship_to === 'buyer' && ! ShopSwitch::DirectSupply->isOn()) {
            throw self::refuse('ship_to', 'Parcels straight to the buyer are switched off. Let it come to you first.');
        }
        if ($now->ship_to === 'buyer' && $now->order->pickup !== null) {
            throw self::refuse('ship_to', 'The buyer collects this order. Let it come to you first.');
        }
    }

    private function lock(int $order): ShopOrder
    {
        return ShopOrder::query()->whereKey($order)->lockForUpdate()->firstOrFail();
    }

    /**
     * @template T
     *
     * @param  list<string>  $from
     * @param  callable(SupplierOrder): T  $change
     * @return T
     */
    private function move(SupplierOrder $order, array $from, callable $change): mixed
    {
        $done = DB::transaction(function () use ($order, $from, $change): mixed {
            $customer = $this->lock($order->order_id);
            $now = SupplierOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            // Somebody else was faster.
            abort_unless(in_array($now->status, $from, true), 409, 'This order was changed meanwhile. Open it again.');
            $now->setRelation('order', $customer);

            return $change($now->load(['lines.item', 'supplier']));
        }, 3);
        if (SupplierOrder::query()->whereKey($order->id)->exists()) {
            $order->refresh();
        }

        return $done;
    }

    private static function refuse(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }
}
