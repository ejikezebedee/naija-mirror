<?php

namespace App\Services\Shop\Shipping;

use App\Mail\ShopOrderSent;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\User;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\Returns\Claims;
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

    /** They left, but the buyer does not have them. */
    private const NOT_THERE = [Shipment::RETURNED, Shipment::LOST, Shipment::DAMAGED];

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
            OrderDesk::mustBeFree($locked);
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
            OrderDesk::mustBeFree($locked);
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
            Claims::lock($order);
            [$lines, $parcels] = $this->contents($order);
            $parcel = $parcels->firstWhere('id', $shipment->id);
            if ($parcel === null || ! in_array($status, Shipment::NEXT[$parcel->status], true) || ($status === Shipment::SENT && ! $order->isPaid())) {
                return null;
            }
            if (in_array($status, Shipment::HOLDS, true) && ! in_array($parcel->status, Shipment::HOLDS, true)) {
                // It turned up after all, but its pieces may be in another parcel by now. Those a return stopped are not.
                $held = $parcels->whereIn('status', Shipment::HOLDS);
                $short = [];
                foreach ($parcel->items as $item) {
                    $line = $lines->firstOrFail('id', $item->order_item_id);
                    $room = $line->quantity - self::sum($held, $line->id, 'quantity');
                    if ($item->quantity > $room) {
                        return null;
                    }
                    $short[$line->id] = max(0, $item->quantity - ($room - ($line->stopped ?? 0)));
                }
                if (array_filter($short) !== []) {
                    $lines->whereIn('id', array_keys(array_filter($short)))->each(fn (ShopOrderItem $line) => $line->update(['stopped' => $line->stopped - $short[$line->id]]));
                    Claims::found($order, array_filter($short), $user);
                }
            }
            $left = in_array($parcel->status, self::AWAY, true) && in_array($status, self::NOT_THERE, true);
            if ($left) {
                $away = $parcels->whereIn('status', self::AWAY);
                if ($parcel->items->contains(fn (ShipmentItem $item) => $item->quantity > self::sum($away, $item->order_item_id, 'quantity') - ($lines->firstOrFail('id', $item->order_item_id)->came_back ?? 0))) {
                    throw ValidationException::withMessages(['status' => 'Pieces of this parcel came back in a return already, so it arrived. Write down what is wrong with them on the return.']);
                }
            }
            if ($status === Shipment::SENT) {
                OrderDesk::mustBeFree($order);
                $typed += ['carrier_name' => $parcel->carrier_name, 'tracking' => $parcel->tracking];
                $parcel->update($this->booked($typed) + $typed);
                $this->leave($order, $lines, $parcels, $parcel, $user);

                return $parcel;
            }
            $early = $left ? $parcel->items->mapWithKeys(fn (ShipmentItem $item) => [$item->order_item_id => min($item->quantity, self::early($lines->firstOrFail('id', $item->order_item_id), $parcels))])->all() : [];
            $parcel->update(['status' => $status] + ($status === Shipment::DELIVERED ? ['delivered_at' => now()] : []));
            if ($status === Shipment::RETURNED && $putBack && Stock::hasBook()) {
                // Never more than is still out: a refund may have put these pieces back before the parcel was here.
                $back = $parcel->items->mapWithKeys(fn (ShipmentItem $item) => [$item->order_item_id => min($item->quantity - ($early[$item->order_item_id] ?? 0), self::sellable($lines->firstOrFail('id', $item->order_item_id), $parcels))])->all();
                $this->stock->change($order, $lines->whereIn('id', array_keys($back)), 'returned', fn (ShopOrderItem $line) => $back[$line->id], $user);
                $parcel->items->each(fn (ShipmentItem $item) => $item->update(['put_back' => $back[$item->order_item_id]]));
            } elseif (array_filter($early) !== [] && Stock::hasBook()) {
                // A refund said they are here and can be sold. They are not.
                $wrong = $lines->whereIn('id', array_keys(array_filter($early)));
                $wrong->each(fn (ShopOrderItem $line) => $line->update(['put_back' => $line->put_back - $early[$line->id]]));
                $this->stock->change($order, $wrong, 'spoilt', fn (ShopOrderItem $line) => -$early[$line->id], $user);
            }
            if ($status === Shipment::RETURNED && ! $order->isPaid() && Tables::ready('shop_return_events')) {
                // The money is back, so these are not sent again: what cannot be sold is out of the stock for good.
                foreach ($parcel->items as $item) {
                    $line = $lines->firstOrFail('id', $item->order_item_id);
                    $rest = $item->quantity - $item->put_back - ($putBack ? $early[$line->id] ?? 0 : 0);
                    $line->update(['kept_out' => $line->kept_out + max(0, min($rest, self::out($line, $parcels)))]);
                }
            }
            $this->write($parcel, $status, $reason, $user);
            // A lost parcel that turns up can be the last one the order waited for.
            $done = $order->sent_at === null && $order->isPaid() && array_filter(self::free($lines, $parcels, self::AWAY)) === [];
            $order->update(['shipping_state' => self::state($lines, $parcels)] + ($done ? ['sent_at' => now()] : []));
            if ($left && ($gone = Claims::gone($order, $parcel)) !== []) {
                $this->stop($order, $gone, $user);
            }
            [$lines, $parcels] = $this->contents($order);
            $this->balance($order, $lines, $parcels, $user);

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
     * and put them into the stock. Not those a return still waits for: somebody looks at them when they are here.
     *
     * @return array<int, int> by order line
     */
    public function takeBack(ShopOrder $order): array
    {
        Claims::lock($order);
        [$lines, $parcels] = $this->contents($order);
        $coming = Claims::coming($order);

        return $lines->mapWithKeys(function (ShopOrderItem $line) use ($parcels, $coming): array {
            $out = max(0, self::sellable($line, $parcels) - ($coming[$line->id] ?? 0));
            $line->update(['put_back' => $line->put_back + $out]);

            return [$line->id => $out];
        })->all();
    }

    /**
     * For a return: pieces that are not with the buyer will not be sent any more. Call it with the order locked.
     *
     * @param  array<int, int>  $pieces  by order line
     * @return array<int, int>|null how many were stopped, by order line; null when some of them are packed, so somebody has to unpack them first
     */
    public function stop(ShopOrder $order, array $pieces, ?User $user): ?array
    {
        [$lines, $parcels] = $this->contents($order);
        $free = self::free($lines, $parcels, Shipment::HOLDS);
        $packed = $parcels->where('status', Shipment::PACKING);
        $stop = [];
        foreach ($lines->whereIn('id', array_keys($pieces)) as $line) {
            $stop[$line->id] = min($pieces[$line->id], $free[$line->id]);
            if ($stop[$line->id] < $pieces[$line->id] && self::sum($packed, $line->id, 'quantity') > 0) {
                return null;
            }
        }
        foreach ($lines->whereIn('id', array_keys(array_filter($stop))) as $line) {
            $line->update(['stopped' => $line->stopped + $stop[$line->id]]);
        }
        $this->balance($order, $lines, $parcels, $user);
        if ($order->shipping_state === 'problem' && $order->sent_at !== null && $parcels->whereIn('status', self::AWAY)->isNotEmpty()) {
            $order->update(['shipping_state' => self::state($lines, $parcels)]);
        }
        if ($stop !== [] && $order->sent_at === null && array_filter(self::free($lines, $parcels, self::AWAY)) === []) {
            // Nothing is left to send. When something left before, the order is as far as its parcels are.
            $order->update(['sent_at' => now(), 'shipping_state' => $parcels->whereNotNull('sent_at')->isEmpty() ? 'stopped' : self::state($lines, $parcels)]);
        }

        return $stop;
    }

    /**
     * Never more is kept for a buyer than still has to be sent. What is too much is given up in this order: pieces that came back
     * and lie aside, those that are not there yet, and only then good ones, which go into the stock. So a buyer who still
     * waits for a piece gets the good one, and one that may be spoilt is never put on sale. Something made to the buyer's own design
     * is not either: nobody else can buy it.
     *
     * @param  Collection<int, ShopOrderItem>  $lines
     * @param  Collection<int, Shipment>  $parcels
     */
    private function balance(ShopOrder $order, Collection $lines, Collection $parcels, ?User $user): void
    {
        $back = [];
        foreach ($lines->filter(fn (ShopOrderItem $line) => $line->stopped > 0) as $line) {
            $away = self::sum($parcels->whereIn('status', self::AWAY), $line->id, 'quantity');
            $here = max(0, self::deducted($line, $parcels) - $line->kept_out - $away - self::sum($parcels->whereIn('status', [Shipment::LOST, Shipment::DAMAGED]), $line->id, 'quantity'));
            $extra = $here + (int) $line->owed - max(0, $line->quantity - $line->stopped - $away);
            if ($extra <= 0) {
                continue;
            }
            $door = $parcels->where('status', Shipment::RETURNED);
            $aside = min($extra, $here, max(0, self::sum($door, $line->id, 'quantity') - self::sum($door, $line->id, 'put_back') - $line->kept_out));
            $owed = min($extra - $aside, (int) $line->owed);
            $good = min($extra - $aside - $owed, $here - $aside);
            $own = $line->artwork_id !== null;
            $back[$line->id] = $own ? 0 : $good;
            $line->update(['owed' => $line->owed - $owed, 'put_back' => $line->put_back + $owed + $back[$line->id], 'kept_out' => $line->kept_out + $aside + ($own ? $good : 0)]);
        }
        if (Stock::hasBook() && array_filter($back) !== []) {
            $this->stock->change($order, $lines->whereIn('id', array_keys($back)), 'returned', fn (ShopOrderItem $line) => $back[$line->id], $user);
        }
    }

    /**
     * For a return: pieces the buyer sent back are here. A refund may have put them into the stock before, when nobody had seen them:
     * that is taken back first, so nothing is there twice and no damaged piece is for sale. One with the buyer's own design never is.
     * Call it with the order locked.
     *
     * @param  array<int, array{here: int, back: int, bad: int}>  $pieces  by order line: how many are here, and of those how many can be sold and how many are damaged
     * @return array<int, int> how many of each line arrived
     */
    public function comeBack(ShopOrder $order, array $pieces, ?User $user): array
    {
        [$lines, $parcels] = $this->contents($order);
        $lines = $lines->whereIn('id', array_keys($pieces));
        $here = $good = $bad = [];
        foreach ($lines as $line) {
            $id = $line->id;
            $here[$id] = min($pieces[$id]['here'], max(0, self::sum($parcels->whereIn('status', self::AWAY), $id, 'quantity') - $line->came_back));
            $early = min($here[$id], self::early($line, $parcels));
            $bad[$id] = min($pieces[$id]['bad'], $here[$id]);
            $good[$id] = ($line->artwork_id !== null ? 0 : min($pieces[$id]['back'], $here[$id] - $bad[$id])) - $early;
            $line->update(['came_back' => $line->came_back + $here[$id], 'put_back' => $line->put_back - $early]);
        }
        if (Stock::hasBook()) {
            $this->stock->change($order, $lines, 'returned', fn (ShopOrderItem $line) => max(0, $good[$line->id]), $user);
            $this->stock->change($order, $lines, 'spoilt', fn (ShopOrderItem $line) => min(0, $good[$line->id]), $user);
            $this->stock->damaged($order, $lines, fn (ShopOrderItem $line) => $bad[$line->id], $user);
        }

        return $here;
    }

    /**
     * We said no after we looked at them, so they go back to the buyer. Call it with the order locked.
     *
     * @param  array<int, array{here: int, bad: int}>  $pieces  by order line: how many were here, and how many of them are counted as damaged
     */
    public function giveAgain(ShopOrder $order, array $pieces, ?User $user): void
    {
        $lines = $order->items()->whereIn('id', array_keys($pieces))->orderBy('product_id')->orderBy('id')->lockForUpdate()->get();
        foreach ($lines as $line) {
            $line->update(['came_back' => max(0, $line->came_back - $pieces[$line->id]['here'])]);
        }
        if (Stock::hasBook()) {
            $this->stock->refusedBack($order, $lines, fn (ShopOrderItem $line) => $pieces[$line->id]['bad'], $user);
        }
    }

    /**
     * How many pieces of each line are with the buyer or on their way. Not those that came back, were lost or damaged on the way, or
     * that the buyer sent back.
     *
     * @return array<int, int> by order line
     */
    public static function held(ShopOrder $order): array
    {
        $parcels = $order->shipments()->with('items')->get();
        $lines = self::posted($order->items()->with('product')->get());
        if ($parcels->isEmpty()) {
            return $lines->mapWithKeys(fn (ShopOrderItem $line) => [$line->id => $order->sent_at !== null && $order->shipping_state !== 'stopped' ? max(0, $line->quantity - ($line->came_back ?? 0)) : 0])->all();
        }

        return $lines->mapWithKeys(fn (ShopOrderItem $line) => [$line->id => max(0, self::sum($parcels->whereIn('status', self::AWAY), $line->id, 'quantity') - ($line->came_back ?? 0))])->all();
    }

    /** With the buyer's address, 13 months after they paid, their tracking numbers go too; for new pieces of a return that is earlier. */
    public function prune(): void
    {
        if (self::ready()) {
            Shipment::query()->where(fn ($q) => $q->whereNotNull('tracking')->orWhereNotNull('tracking_url'))
                ->whereIn('order_id', ShopOrder::query()->select('id')->where('paid_at', '<', now()->subMonthsNoOverflow(13))->orWhere(fn ($gone) => $gone->where('needs_delivery', true)->whereNull('delivery')))->update(['tracking' => null, 'tracking_url' => null]);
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
        if ($parcels->isEmpty() && $order->sent_at !== null && $order->shipping_state !== 'stopped' && $lines->isNotEmpty()) {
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
            $more = max(0, $away - self::deducted($line, $parcels) + ($line->kept_out ?? 0));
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

        return $lines->mapWithKeys(fn (ShopOrderItem $line) => [$line->id => max(0, $line->quantity - ($line->stopped ?? 0) - self::sum($held, $line->id, 'quantity'))])->all();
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
     * Those of them that can come back: not the ones that are lost, damaged or kept out, and not the ones a buyer sent back already.
     *
     * @param  Collection<int, Shipment>  $parcels
     */
    private static function out(ShopOrderItem $line, Collection $parcels): int
    {
        return max(0, self::deducted($line, $parcels) - ($line->came_back ?? 0) - ($line->kept_out ?? 0) - self::sum($parcels->whereIn('status', [Shipment::LOST, Shipment::DAMAGED]), $line->id, 'quantity'));
    }

    /**
     * Those a refund put into the stock although the buyer still has them, or they are on their way: more are with the buyer than the
     * stock counts as gone.
     *
     * @param  Collection<int, Shipment>  $parcels
     */
    private static function early(ShopOrderItem $line, Collection $parcels): int
    {
        return min($line->put_back ?? 0, max(0, self::sum($parcels->whereIn('status', self::AWAY), $line->id, 'quantity') - ($line->came_back ?? 0) - self::out($line, $parcels)));
    }

    /**
     * Nobody else can buy something made to the buyer's own design.
     *
     * @param  Collection<int, Shipment>  $parcels
     */
    private static function sellable(ShopOrderItem $line, Collection $parcels): int
    {
        return $line->artwork_id !== null ? 0 : self::out($line, $parcels);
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
