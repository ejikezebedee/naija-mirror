<?php

namespace App\Services\Shop\Returns;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\ShopReturnItem;
use App\Models\User;
use App\Services\Shop\Shipping\Parcels;
use Illuminate\Support\Collection;

/**
 * Which piece belongs to which return. Pieces of one size look the same, so it is decided once, when a parcel gets lost or comes
 * back, and written down: those pieces of the return are "stopped" and never sent again. Nothing is guessed again later.
 * Always called with the order locked.
 *
 * With the buyer = in parcels that left and did not get lost or come back, less those the buyer sent back.
 */
final class Claims
{
    /**
     * How many pieces of each line the buyer has that no other return was accepted for.
     *
     * @return array<int, int> by order line
     */
    public static function free(ShopReturn $return, ShopOrder $order): array
    {
        $free = Parcels::held($order);
        foreach (self::accepted($order) as $other) {
            foreach ($other->is($return) ? [] : $other->items as $item) {
                $theirs = $item->quantity - (int) $item->stopped - (int) $item->arrived;
                $free[$item->order_item_id] = max(0, ($free[$item->order_item_id] ?? 0) - $theirs);
            }
        }

        return $free;
    }

    /**
     * A parcel got lost or came back from the door. Finds out whose pieces were in it and writes it down.
     *
     * A piece the buyer said is missing is the lost one, and one that came back from the door is the one they had to send back.
     * Otherwise it is one nobody asked about, and will be sent again; but the returns never claim more than the buyer still has.
     *
     * @return array<int, int> pieces that are not sent again, by order line
     */
    public static function gone(ShopOrder $order, Shipment $parcel): array
    {
        $returns = self::accepted($order)->filter(fn (ShopReturn $r) => self::waiting($r) || self::settled($r))
            ->sortBy([fn (ShopReturn $a, ShopReturn $b) => [$b->reason === 'missing', self::waiting($b), $b->approved_at, $b->id] <=> [$a->reason === 'missing', self::waiting($a), $a->approved_at, $a->id]])->values();
        if ($returns->isEmpty()) {
            return [];
        }
        // Those somebody looked at are here, or were not in the buyer's parcel and not paid.
        $many = fn (ShopReturnItem $i): int => max(0, $i->quantity - (int) $i->stopped - (int) $i->arrived - (int) $i->missing);
        $held = Parcels::held($order);
        $stop = [];
        foreach ($parcel->items as $piece) {
            /** @var ShipmentItem $piece */
            $line = $piece->order_item_id;
            $claims = $returns->flatMap(fn (ShopReturn $r) => $r->items->where('order_item_id', $line)->map(fn (ShopReturnItem $i) => ['of' => $r, 'item' => $i]))->values();
            $rest = $piece->quantity;
            $over = (int) $claims->sum(fn (array $claim) => $many($claim['item'])) - ($held[$line] ?? 0);
            foreach ([true, false] as $sure) {
                foreach ($claims as ['of' => $return, 'item' => $item]) {
                    $most = $many($item);
                    // A parcel that left after the return was accepted holds other pieces.
                    $its = $parcel->sent_at <= $return->approved_at && ($return->reason === 'missing' || ($parcel->status === Shipment::RETURNED && $return->send_back === true && self::waiting($return)));
                    $take = min($rest, $most, $sure ? ($its ? $most : 0) : max(0, $over));
                    if ($take > 0) {
                        $item->update(['stopped' => (int) $item->stopped + $take, 'found' => max(0, (int) $item->found - $take) ?: null]);
                        $rest -= $take;
                        $over -= $take;
                        $stop[$line] = ($stop[$line] ?? 0) + $take;
                        $return->note('stopped');
                    }
                }
            }
        }
        foreach ($returns as $return) {
            $return->stopWaiting();
        }

        return $stop;
    }

    /**
     * A lost parcel arrived after all, so pieces that were not to be sent any more are with the buyer. What somebody accepted for
     * them without paying is decided again. Those that wait for a decision, because the buyer withdrew meanwhile, count too.
     *
     * @param  array<int, int>  $pieces  by order line
     */
    public static function found(ShopOrder $order, array $pieces, ?User $user): void
    {
        $paid = fn (ShopReturn $r): bool => $r->new_order_id !== null || ($r->refund_key !== null && ! $r->refundFailed());
        $settled = fn (ShopReturn $r): int => $r->status === ShopReturn::DONE && ! $r->refundFailed() ? 1 : 0;
        $returns = self::all($order)->sortBy([fn (ShopReturn $a, ShopReturn $b) => [$settled($a), $b->reason === 'missing', $b->id] <=> [$settled($b), $a->reason === 'missing', $a->id]]);
        foreach ($returns as $return) {
            $here = 0;
            foreach ($return->items as $item) {
                $take = min($pieces[$item->order_item_id] ?? 0, (int) $item->stopped);
                if ($take > 0) {
                    $pieces[$item->order_item_id] -= $take;
                    $here += $take;
                    // Somebody looked at the others already: this one was not in that parcel. Once it was paid, it stays paid, and
                    // is written down in case somebody decides about the return again.
                    $item->update(['stopped' => $item->stopped - $take] + match (true) {
                        $paid($return) => ['found' => (int) $item->found + $take],
                        $return->inspected_at !== null => ['missing' => (int) $item->missing + $take],
                        default => [],
                    });
                }
            }
            if ($here > 0) {
                $return->note('found', $user);
                if ($return->status === ShopReturn::APPROVED || $return->refundFailed()) {
                    self::again($return);
                }
            }
        }
    }

    /**
     * A refund ended. When it did not go, somebody decides about the return again. When it went after all and the return was closed
     * meanwhile, that is how it ended. Call it with the order locked.
     */
    public static function refundEnded(ShopRefund $refund, bool $went): void
    {
        if (($return = ShopReturn::ofRefund($refund, true)) === null) {
            return;
        }
        if (! $went && $return->refund_key === $refund->uuid) {
            self::openAgain($return);
        } elseif ($went && $return->status === ShopReturn::DONE) {
            $return->endWithEarlierRefund();
        }
    }

    /** Somebody decides about a paid return again: pieces that turned up since it was paid are with the buyer, and not to be paid. */
    public static function openAgain(ShopReturn $return): void
    {
        $found = $return->items()->lockForUpdate()->get()->filter(fn (ShopReturnItem $item) => (int) $item->found > 0);
        $found->each(fn (ShopReturnItem $item) => $item->update(['found' => null] + ($return->inspected_at === null ? [] : ['missing' => (int) $item->missing + $item->found])));
        if ($found->isNotEmpty()) {
            self::again($return);
        }
    }

    /** Nobody looked at the pieces yet: whether they have to come back is asked once more. */
    private static function again(ShopReturn $return): void
    {
        if ($return->inspected_at === null) {
            $return->update($return->withoutRefund() + ['status' => ShopReturn::ASKED, 'approved_at' => null, 'send_back' => null, 'closed_at' => null]);
        }
    }

    /**
     * Orders, returns, products: whoever needs the returns of an order later locks them here, before the products. Nothing is read
     * without a lock here, see Stock::record().
     *
     * @return Collection<int, ShopReturn>
     */
    public static function lock(ShopOrder $order): Collection
    {
        if (! Returns::ready()) {
            return collect();
        }
        $returns = ShopReturn::query()->where('order_id', $order->id)->whereNotIn('status', [ShopReturn::REFUSED, ShopReturn::CANCELLED])->orderBy('id')->lockForUpdate()->get();
        $items = ShopReturnItem::query()->whereIn('return_id', $returns->modelKeys())->orderBy('id')->lockForUpdate()->get()->groupBy('return_id');

        return $returns->each(fn (ShopReturn $r) => $r->setRelation('items', $items->get($r->id, new \Illuminate\Database\Eloquent\Collection)))->toBase();
    }

    /**
     * How many pieces of each line the buyer still has to send, and somebody has to look at.
     *
     * @return array<int, int> by order line
     */
    public static function coming(ShopOrder $order): array
    {
        return self::accepted($order)->filter(fn (ShopReturn $r) => self::waiting($r) && $r->send_back === true)->flatMap(fn (ShopReturn $r) => $r->items)->groupBy('order_item_id')->map(fn (Collection $items) => (int) $items->sum(fn (ShopReturnItem $i) => $i->comesBack()))->all();
    }

    /** @return Collection<int, ShopReturn> */
    private static function accepted(ShopOrder $order): Collection
    {
        return self::all($order)->whereNotNull('approved_at');
    }

    /** @return Collection<int, ShopReturn> */
    private static function all(ShopOrder $order): Collection
    {
        return self::lock($order)->each(fn (ShopReturn $r) => $r->items->load('line.product'));
    }

    /** Accepted, and nobody looked at the pieces yet. */
    private static function waiting(ShopReturn $return): bool
    {
        return in_array($return->status, [ShopReturn::APPROVED, ShopReturn::RECEIVED], true);
    }

    /**
     * The buyer has all the money or new pieces for it, or gets them. One that was solved in another way still gets its pieces. After
     * a withdrawal the contract is over, so with any money for it nothing is sent again, also when a little less went back.
     */
    private static function settled(ShopReturn $return): bool
    {
        return $return->status === ShopReturn::DONE && ($return->new_order_id !== null || ($return->refund_key !== null && ($return->kind === ShopReturn::WITHDRAWAL || $return->refundFailed() || Worth::open($return) === 0)));
    }
}
