<?php

namespace App\Services\Shop\Shipping;

use App\Mail\ShopOrderSent;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\User;
use App\Services\Shop\Stock;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one place parcels are written. The order's row is always locked first, then its products (Stock::change), so two
 * people never pack the same piece. Inside a transaction everything is read with a lock: see Stock::record().
 *
 * @phpstan-type Typed array{carrier_name?: string|null, tracking?: string|null, weight_grams?: int|null, cost_minor?: int|null, cost_currency?: string|null}
 */
final class Parcels
{
    /** Pieces in these states left and need no other parcel. */
    private const AWAY = [Shipment::SENT, Shipment::UNDELIVERABLE, Shipment::DELIVERED];

    public function __construct(private readonly Stock $stock) {}

    /** False between the start of a new release and its database change: an order then has one "sent" button, as before. */
    public static function ready(): bool
    {
        return Tables::ready('shipment_events');
    }

    public static function isOn(): bool
    {
        return self::ready() && ShopSwitch::Parcels->isOn();
    }

    /**
     * How many pieces of each line can still go into a parcel.
     *
     * @return array<int, int> by order line; files and other things nobody posts are not there
     */
    public static function left(ShopOrder $order): array
    {
        $parcels = $order->shipments()->with('items')->get();
        if ($parcels->isEmpty() && $order->sent_at !== null) {
            return [];
        }

        return self::free(self::posted($order->items()->with('product')->get()), $parcels, Shipment::HOLDS);
    }

    /**
     * Packs pieces into a new parcel and, with $send, says it is on its way.
     *
     * @param  array<int, int>  $pieces  by order line
     * @param  Typed  $typed
     * @param  string  $form  the form it came from: the same one again makes no second parcel
     * @return array{0: Shipment, 1: bool|null, 2: bool}|null the parcel, whether the buyer's email left, and whether it is new; null when nothing may be sent
     */
    public function pack(ShopOrder $order, array $pieces, array $typed, ?User $user, bool $send, string $form): ?array
    {
        $pieces = array_filter($pieces);
        $parcel = DB::transaction(function () use ($order, $pieces, $typed, $user, $send, $form): ?Shipment {
            $locked = $this->lock($order->id);
            $twice = $locked->shipments()->where('form_id', $form)->lockForUpdate()->first();
            if ($twice !== null) {
                return $twice;
            }
            if (! $locked->isPaid() || ! $locked->needs_delivery) {
                return null;
            }
            [$lines, $parcels] = $this->contents($locked);
            $left = self::free($lines, $parcels, Shipment::HOLDS);
            if ($pieces === [] || collect($pieces)->contains(fn (int $many, int $line) => $many > ($left[$line] ?? 0))) {
                throw ValidationException::withMessages(['pieces' => $pieces === [] ? 'Choose what is in this parcel.' : 'There are fewer pieces left to send. Look at the parcels of this order again.']);
            }
            $parcel = $this->add($locked, $parcels, $pieces, $typed, $form);
            if ($send) {
                $this->leave($locked, $lines, $parcels->push($parcel), $parcel, $user);
            } else {
                $this->write($parcel, Shipment::PACKING, null, $user);
            }

            return $parcel;
        }, 3);
        $order->refresh();

        if ($parcel === null) {
            return null;
        }
        // The first press told the buyer already.
        return $parcel->wasRecentlyCreated ? [$parcel, $send ? $this->tell($order, $parcel) : null, true] : [$parcel, null, false];
    }

    /**
     * Everything that has not left goes now, in one parcel. For an order that was sent already, only its tracking changes.
     *
     * @return bool|null false when the email did not leave; null when there is nothing to send
     */
    public function sendRest(ShopOrder $order, ?string $tracking, ?User $user = null): ?bool
    {
        $done = DB::transaction(function () use ($order, $tracking, $user): Shipment|bool|null {
            $locked = $this->lock($order->id);
            if (! $locked->isPaid() || ! $locked->needs_delivery) {
                return null;
            }
            [$lines, $parcels] = $this->contents($locked);
            if ($locked->sent_at !== null) {
                $last = $parcels->whereNotNull('sent_at')->last();
                if ($last === null) {
                    $locked->update(['tracking' => $tracking]);
                } else {
                    $this->follow($locked, $parcels, $last, ['carrier_name' => $last->carrier_name, 'tracking' => $tracking], $user);
                }

                return true;
            }
            if (array_filter(self::free($lines, $parcels, self::AWAY)) === []) {
                return null; // every piece is on its way or with the buyer
            }
            // What was packed but not sent goes along.
            foreach ($parcels->where('status', Shipment::PACKING) as $packed) {
                $packed->update(['status' => Shipment::CANCELLED]);
                $this->write($packed, Shipment::CANCELLED, null, $user);
            }
            $parcel = $this->add($locked, $parcels, array_filter(self::free($lines, $parcels, Shipment::HOLDS)), ['tracking' => $tracking]);
            $this->leave($locked, $lines, $parcels->push($parcel), $parcel, $user);

            return $parcel;
        }, 3);
        $order->refresh();

        return $done instanceof Shipment ? $this->tell($order, $done) : $done;
    }

    /**
     * What happened to a parcel next.
     *
     * @param  Typed  $typed  when it leaves now
     * @param  bool  $putBack  its pieces are here and can be sold to others
     * @return bool|null null when this cannot happen to it; false when it left but the buyer's email did not
     */
    public function move(Shipment $shipment, string $status, ?string $reason, bool $putBack, array $typed, ?User $user): ?bool
    {
        $done = DB::transaction(function () use ($shipment, $status, $reason, $putBack, $typed, $user): ?Shipment {
            $order = $this->lock($shipment->order_id);
            [$lines, $parcels] = $this->contents($order);
            $parcel = $parcels->firstWhere('id', $shipment->id);
            if ($parcel === null || ! in_array($status, Shipment::NEXT[$parcel->status], true) || ($status === Shipment::SENT && ! $order->isPaid())) {
                return null;
            }
            if (in_array($status, Shipment::HOLDS, true) && ! in_array($parcel->status, Shipment::HOLDS, true)) {
                // It turned up after all, but its pieces may be in another parcel by now.
                $left = self::free($lines, $parcels, Shipment::HOLDS);
                if ($parcel->items->contains(fn (ShipmentItem $item) => $item->quantity > ($left[$item->order_item_id] ?? 0))) {
                    return null;
                }
            }
            if ($status === Shipment::SENT) {
                $typed += ['carrier_name' => $parcel->carrier_name, 'tracking' => $parcel->tracking];
                $parcel->update($this->booked($typed) + $typed);
                $this->leave($order, $lines, $parcels, $parcel, $user);

                return $parcel;
            }
            $parcel->update(['status' => $status] + ($status === Shipment::DELIVERED ? ['delivered_at' => now()] : []));
            if ($status === Shipment::RETURNED && $putBack && Stock::hasBook()) {
                // Never more than is still out: a refund may have put these pieces back before the parcel was here.
                $back = $parcel->items->mapWithKeys(fn (ShipmentItem $item) => [$item->order_item_id => min($item->quantity, self::out($lines->firstOrFail('id', $item->order_item_id), $parcels))])->all();
                $this->stock->change($order, $lines->whereIn('id', array_keys($back)), 'returned', fn (ShopOrderItem $line) => $back[$line->id], $user);
                $parcel->items->each(fn (ShipmentItem $item) => $item->update(['put_back' => $back[$item->order_item_id]]));
            }
            $this->write($parcel, $status, $reason, $user);
            // A lost parcel that turns up can be the last one the order waited for.
            $done = $order->sent_at === null && $order->isPaid() && array_filter(self::free($lines, $parcels, self::AWAY)) === [];
            $order->update(['shipping_state' => self::state($lines, $parcels)] + ($done ? ['sent_at' => now()] : []));

            return $parcel;
        }, 3);
        if ($done === null) {
            return null;
        }

        return $status === Shipment::SENT ? $this->tell($done->order()->firstOrFail(), $done) : true;
    }

    /**
     * Corrects who carries a parcel and its number, weight or cost. The buyer sees it on the order's page.
     *
     * @param  Typed  $typed
     */
    public function correct(Shipment $shipment, array $typed, ?User $user): void
    {
        DB::transaction(function () use ($shipment, $typed, $user): void {
            $order = $this->lock($shipment->order_id);
            [, $parcels] = $this->contents($order);
            $parcel = $parcels->firstWhere('id', $shipment->id);
            if ($parcel !== null) {
                $this->follow($order, $parcels, $parcel, $typed, $user);
            }
        }, 3);
    }

    /**
     * For a refund: the pieces of each line that are still out, written down as put back. Call it with the order locked,
     * and put them into the stock.
     *
     * @return array<int, int> by order line
     */
    public function takeBack(ShopOrder $order): array
    {
        [$lines, $parcels] = $this->contents($order);

        return $lines->mapWithKeys(function (ShopOrderItem $line) use ($parcels): array {
            $out = self::out($line, $parcels);
            $line->update(['put_back' => $line->put_back + $out]);

            return [$line->id => $out];
        })->all();
    }

    /** With the buyer's address, 13 months after they paid, their tracking numbers go too. */
    public function prune(): void
    {
        if (self::ready()) {
            Shipment::query()->where(fn ($q) => $q->whereNotNull('tracking')->orWhereNotNull('tracking_url'))
                ->whereIn('order_id', ShopOrder::query()->select('id')->where('paid_at', '<', now()->subMonthsNoOverflow(13)))->update(['tracking' => null, 'tracking_url' => null]);
        }
    }

    private function lock(int $order): ShopOrder
    {
        return ShopOrder::query()->whereKey($order)->lockForUpdate()->firstOrFail();
    }

    /**
     * An order sent before there were parcels gets one for everything, so its history goes on.
     *
     * @return array{0: Collection<int, ShopOrderItem>, 1: Collection<int, Shipment>}
     */
    private function contents(ShopOrder $order): array
    {
        $all = $order->items()->orderBy('product_id')->orderBy('id')->lockForUpdate()->get();
        $products = Product::query()->whereKey($all->pluck('product_id')->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $lines = self::posted($all->each(fn (ShopOrderItem $line) => $line->setRelation('product', $products->get($line->product_id))));
        $parcels = $order->shipments()->lockForUpdate()->get();
        $items = ShipmentItem::query()->whereIn('shipment_id', $parcels->modelKeys())->orderBy('id')->lockForUpdate()->get()->groupBy('shipment_id');
        $parcels->each(fn (Shipment $parcel) => $parcel->setRelation('items', $items->get($parcel->id, new \Illuminate\Database\Eloquent\Collection)));
        if ($parcels->isEmpty() && $order->sent_at !== null && $lines->isNotEmpty()) {
            $parcel = $this->add($order, $parcels, $lines->pluck('quantity', 'id')->all(), ['tracking' => $order->tracking]);
            $parcel->update(['status' => Shipment::SENT, 'sent_at' => $order->sent_at]);
            $parcel->events()->create(['status' => Shipment::SENT, 'created_at' => $order->sent_at]);
            $parcels->push($parcel);
        }

        return [$lines, $parcels];
    }

    /**
     * @param  Collection<int, Shipment>  $parcels
     * @param  array<int, int>  $pieces
     * @param  Typed  $typed
     */
    private function add(ShopOrder $order, Collection $parcels, array $pieces, array $typed, ?string $form = null): Shipment
    {
        $parcel = $order->shipments()->create(['number' => (int) $parcels->max('number') + 1, 'status' => Shipment::PACKING, 'carrier' => ByHand::KEY, 'form_id' => $form] + $this->booked($typed) + $typed);
        foreach ($pieces as $line => $many) {
            $parcel->items()->create(['order_item_id' => $line, 'quantity' => $many]);
        }

        return $parcel->setRelation('items', $parcel->items()->lockForUpdate()->get());
    }

    /**
     * @param  Typed  $typed
     * @return array{carrier_name: string|null, tracking: string|null, tracking_url: string|null}
     */
    private function booked(array $typed): array
    {
        return Carriers::get(ByHand::KEY)->book(['carrier_name' => $typed['carrier_name'] ?? null, 'tracking' => $typed['tracking'] ?? null]);
    }

    /**
     * The parcel leaves now. Pieces that were not there when the buyer paid, and pieces sent a second time, leave the
     * stock with it; all others left it with the payment.
     *
     * @param  Collection<int, ShopOrderItem>  $lines
     * @param  Collection<int, Shipment>  $parcels  with this one
     */
    private function leave(ShopOrder $order, Collection $lines, Collection $parcels, Shipment $parcel, ?User $user): void
    {
        $parcel->update(['status' => Shipment::SENT, 'sent_at' => now()]);
        $owed = $again = [];
        foreach ($parcel->items as $item) {
            $line = $lines->firstOrFail('id', $item->order_item_id);
            $away = self::sum($parcels->whereNotNull('sent_at')->where('status', '!=', Shipment::RETURNED), $line->id, 'quantity');
            $more = max(0, $away - self::deducted($line, $parcels));
            $owed[$line->id] = min($more, $line->owed ?? 0);
            $again[$line->id] = $more - $owed[$line->id];
        }
        foreach (Stock::hasBook() ? ['owed' => array_filter($owed), 'resent' => array_filter($again)] : [] as $reason => $pieces) {
            if ($pieces !== []) {
                $this->stock->change($order, $lines->whereIn('id', array_keys($pieces)), $reason, fn (ShopOrderItem $line) => -$pieces[$line->id], $user);
            }
        }
        foreach (Stock::hasBook() ? $parcel->items : [] as $item) {
            if ($owed[$item->order_item_id] > 0) {
                $line = $lines->firstOrFail('id', $item->order_item_id);
                $line->update(['owed' => $line->owed - $owed[$line->id]]);
            }
            if ($again[$item->order_item_id] > 0) {
                $item->update(['taken' => $again[$item->order_item_id]]);
            }
        }
        $this->write($parcel, Shipment::SENT, null, $user);
        $waiting = array_filter(self::free($lines, $parcels, self::AWAY));
        $order->update(['sent_at' => $order->sent_at ?? ($waiting === [] ? now() : null), 'tracking' => $parcel->tracking, 'shipping_state' => self::state($lines, $parcels)]);
        $order->note('sent', $user);
    }

    /**
     * @param  Collection<int, Shipment>  $parcels
     * @param  Typed  $typed
     */
    private function follow(ShopOrder $order, Collection $parcels, Shipment $parcel, array $typed, ?User $user): void
    {
        $before = $parcel->tracking;
        $parcel->update($this->booked($typed) + $typed);
        if ($parcel->sent_at === null || $before === $parcel->tracking) {
            return;
        }
        if ($parcels->whereNotNull('sent_at')->last()?->is($parcel)) {
            $order->update(['tracking' => $parcel->tracking]);
        }
        $order->note('tracking', $user);
    }

    /**
     * Pieces of each line that are in no parcel of these states.
     *
     * @param  Collection<int, ShopOrderItem>  $lines
     * @param  Collection<int, Shipment>  $parcels
     * @param  array<int, string>  $states
     * @return array<int, int>
     */
    private static function free(Collection $lines, Collection $parcels, array $states): array
    {
        $held = $parcels->whereIn('status', $states);

        return $lines->mapWithKeys(fn (ShopOrderItem $line) => [$line->id => max(0, $line->quantity - self::sum($held, $line->id, 'quantity'))])->all();
    }

    /**
     * Pieces of a line that the stock counts as gone.
     *
     * @param  Collection<int, Shipment>  $parcels
     */
    private static function deducted(ShopOrderItem $line, Collection $parcels): int
    {
        return $line->quantity - ($line->owed ?? 0) + self::sum($parcels, $line->id, 'taken') - self::sum($parcels, $line->id, 'put_back') - ($line->put_back ?? 0);
    }

    /**
     * Those of them that can come back: not the ones that are lost or damaged.
     *
     * @param  Collection<int, Shipment>  $parcels
     */
    private static function out(ShopOrderItem $line, Collection $parcels): int
    {
        return max(0, self::deducted($line, $parcels) - self::sum($parcels->whereIn('status', [Shipment::LOST, Shipment::DAMAGED]), $line->id, 'quantity'));
    }

    /** @param  Collection<int, Shipment>  $parcels */
    private static function sum(Collection $parcels, int $line, string $number): int
    {
        return (int) $parcels->sum(fn (Shipment $parcel) => $parcel->items->where('order_item_id', $line)->sum($number));
    }

    /**
     * How far the whole order is. A parcel that was lost or came back is a problem only until its pieces are sent again.
     *
     * @param  Collection<int, ShopOrderItem>  $lines
     * @param  Collection<int, Shipment>  $parcels
     */
    private static function state(Collection $lines, Collection $parcels): ?string
    {
        $away = $parcels->whereNotNull('sent_at');
        $missing = array_filter(self::free($lines, $parcels, self::AWAY)) !== [];

        return match (true) {
            $away->isEmpty() => null,
            $away->contains('status', Shipment::UNDELIVERABLE), $missing && $away->whereIn('status', [Shipment::RETURNED, Shipment::LOST, Shipment::DAMAGED])->isNotEmpty() => 'problem',
            $missing => 'part',
            $away->contains('status', Shipment::SENT) => 'sent',
            default => 'delivered',
        };
    }

    /**
     * @param  Collection<int, ShopOrderItem>  $lines
     * @return Collection<int, ShopOrderItem>
     */
    private static function posted(Collection $lines): Collection
    {
        // A product that is gone was one that was sent: files are never deleted while somebody bought them.
        return $lines->filter(fn (ShopOrderItem $line) => $line->product === null || $line->product->isPosted())->values();
    }

    private function write(Shipment $parcel, string $status, ?string $reason, ?User $user): void
    {
        $parcel->events()->create(['status' => $status, 'reason' => $reason, 'user_id' => $user?->id]);
    }

    /** After everything is written: a failed email never undoes it. */
    private function tell(ShopOrder $order, Shipment $parcel): bool
    {
        try {
            Mail::to($order->email)->send(new ShopOrderSent($order, $parcel));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
