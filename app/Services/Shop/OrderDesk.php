<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ProductionJob;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopOrderNote;
use App\Models\ShopReturn;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the office does with an order beside its money and its parcels: notes, tags, who looks after it, a hold, and the
 * corrections a buyer asks for before it leaves. The order's row is always locked first, then its products.
 */
final class OrderDesk
{
    /** Why an order waits. A fixed list, because the history is kept longer than anything about the buyer. */
    public const REASONS = ['address' => 'The address must be checked', 'payment' => 'The payment must be checked', 'stock' => 'Something is not here yet', 'buyer' => 'The buyer asked us to wait', 'design' => 'The design must be checked', 'recall' => 'There is a safety recall for something in it', 'other' => 'Another reason'];

    /** Any one of these rights: this person does something with orders, and does not only read them. */
    public const WORK = ['shop.send', 'shop.care', 'shop.production', 'shop.refund'];

    /** What the list can show. */
    public const SHOWS = ['to-send' => 'To send', 'held' => 'On hold', 'short' => 'Pieces missing', 'problems' => 'Problem with a parcel', 'sent' => 'Sent', 'delivered' => 'Delivered', 'refunded' => 'Refunded', 'unpaid' => 'Not paid'];

    public const NOTES_MONTHS = 13;

    public function __construct(private readonly Stock $stock) {}

    /** False between the start of a new release and its database change. */
    public static function ready(): bool
    {
        return Tables::ready('shop_order_notes');
    }

    public static function isOn(): bool
    {
        return ShopSwitch::OrderDesk->isOn() && self::ready();
    }

    public static function holds(ShopOrder $order): bool
    {
        return $order->held_at !== null && $order->isPaid() && self::isOn();
    }

    /** Asked with the order locked, before anything of it is packed, sent, made or ordered. */
    public static function mustBeFree(ShopOrder $order): void
    {
        if (self::holds($order)) {
            throw self::refuse('hold', 'This order is on hold: '.mb_strtolower(self::REASONS[$order->held_reason] ?? self::REASONS['other']).'. End the hold first.');
        }
    }

    /** @return bool false when it does not wait for a parcel, or is on hold for this reason already */
    public function hold(ShopOrder $order, string $reason, ?User $user): bool
    {
        return $this->change($order, function (ShopOrder $now) use ($reason, $user): bool {
            if (! $now->toSend() || ($now->held_at !== null && $now->held_reason === $reason)) {
                return false;
            }
            $now->update(['held_at' => $now->held_at ?? now(), 'held_reason' => $reason]);
            $now->note('held', $user);

            return true;
        });
    }

    public function release(ShopOrder $order, ?User $user): bool
    {
        return $this->change($order, function (ShopOrder $now) use ($user): bool {
            if ($now->held_at === null) {
                return false;
            }
            $now->update(['held_at' => null, 'held_reason' => null]);
            $now->note('released', $user);

            return true;
        });
    }

    public function assign(ShopOrder $order, ?int $to): bool
    {
        return $this->change($order, fn (ShopOrder $now): bool => $now->assigned_to !== $to && $now->update(['assigned_to' => $to]));
    }

    public function tag(ShopOrder $order, string $tag): bool
    {
        return DB::table('shop_order_tags')->insertOrIgnore(['order_id' => $order->id, 'tag' => $tag, 'created_at' => now()]) > 0;
    }

    public function untag(ShopOrder $order, string $tag): bool
    {
        return DB::table('shop_order_tags')->where('order_id', $order->id)->where('tag', $tag)->delete() > 0;
    }

    /**
     * Another street, town, name or phone number while everything is still here. The country and the delivery price stay: for
     * another one the buyer would have to pay something else.
     *
     * @param  array<string, string>  $address
     */
    public function correctAddress(ShopOrder $order, array $address, ?User $user): bool
    {
        return $this->change($order, function (ShopOrder $now) use ($address, $user): bool {
            if ($now->delivery === null || ($why = $this->whyFixed($now)) !== null) {
                throw self::refuse('address', $why ?? 'The address of this order was deleted.');
            }
            $new = array_replace($now->delivery, array_intersect_key($address, array_flip($now->pickup === null ? ['name', 'street', 'city', 'region', 'postcode', 'phone'] : ['name', 'phone'])));
            if ($now->pickup === null && Shop::zone($new['country'], $new['region'] ?? '') !== Shop::zone($now->delivery['country'], $now->delivery['region'] ?? '')) {
                throw self::refuse('address', 'This place has other delivery prices. Give the money back and let the buyer order again, or send it to the first address.');
            }
            if ($new === $now->delivery) {
                return false;
            }
            $now->update(['delivery' => $new]);
            $now->note('address', $user);

            return true;
        });
    }

    /** Why the address can no longer change; null when it can. The order is locked, or this is only for showing. */
    public function whyFixed(ShopOrder $order): ?string
    {
        if (! $order->isPaid() || ! $order->needs_delivery || (Parcels::ready() ? array_filter(Parcels::left($order)) === [] : $order->sent_at !== null)) {
            return 'Nothing of this order waits for a parcel any more.';
        }
        if (Parcels::ready() && $order->shipments()->where('status', Shipment::SENT)->lockForUpdate()->exists()) {
            return 'A parcel is on its way to this address. Wait until it arrives or comes back.';
        }
        // A supplier who sends it to the buyer has the old address.
        if (Supply::ready() && SupplierOrder::query()->where('order_id', $order->id)->where('ship_to', 'buyer')->whereIn('status', SupplierOrder::SHOWN)->lockForUpdate()->exists()) {
            return 'A supplier has the address already. Tell them first, or cancel that supplier order.';
        }

        return null;
    }

    /**
     * All pieces of one line in another size of the same product, before any of them is packed, made or ordered. The money stays
     * as it is: every size has the same price.
     */
    public function swapSize(ShopOrder $order, int $line, string $size, ?User $user): void
    {
        DB::transaction(function () use ($order, $line, $size, $user): void {
            $now = $this->lock($order);
            $item = $now->items()->whereKey($line)->lockForUpdate()->firstOrFail();
            $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
            if (($why = $this->whyNoOtherSize($now, $item, $product)) !== null || $product === null) {
                throw self::refuse('size', $why ?? 'This product is gone.');
            }
            if ($size === $item->option || ! $product->hasOption($size)) {
                throw self::refuse('size', 'Choose another size of this product.');
            }
            if ($product->room($size)['now'] < $item->quantity) {
                throw self::refuse('size', 'There are not enough pieces in '.$size.'.');
            }
            if (Stock::hasBook()) {
                $this->stock->change($now, collect([$item]), 'swapped', fn (ShopOrderItem $i) => $i->quantity, $user);
            }
            $item->update(['option' => $size, 'sku' => Stock::hasBook() ? $product->variants()->where('option', $size)->value('sku') : $item->sku]);
            if (Stock::hasBook()) {
                $this->stock->change($now, collect([$item]), 'swapped', fn (ShopOrderItem $i) => -$i->quantity, $user);
            }
            $now->note('size', $user);
        }, 3);
        $order->refresh()->unsetRelation('items');
    }

    /** Null when the size can change. */
    public function whyNoOtherSize(ShopOrder $order, ShopOrderItem $item, ?Product $product): ?string
    {
        return match (true) {
            $product === null || ! $product->isPosted() || ! $product->options || $item->artwork_id !== null => 'The size of this product cannot be changed here.',
            ! $order->toSend() => 'This order does not wait for a parcel any more.',
            $item->owed > 0 || $item->put_back || $item->came_back || $item->stopped || $item->kept_out || $item->later_note !== null => 'Pieces of this line are still to come, or were stopped. The size cannot be changed here.',
            Parcels::ready() && $order->shipments()->where('status', '!=', Shipment::CANCELLED)->whereHas('items', fn (Builder $q) => $q->where('order_item_id', $item->id))->lockForUpdate()->exists() => 'It is packed or has left already. Unpack it first.',
            Supply::ready() && SupplierOrderLine::query()->where('item_id', $item->id)->whereHas('supplierOrder', fn (Builder $q) => $q->whereNotIn('status', SupplierOrder::ENDED))->lockForUpdate()->exists() => 'It is on a supplier order. Cancel that first.',
            Supply::ready() && ProductionJob::query()->where('item_id', $item->id)->where('status', '!=', 'cancelled')->lockForUpdate()->exists() => 'It is being made already.',
            Returns::ready() && $order->returns()->whereIn('status', ShopReturn::OPEN)->lockForUpdate()->exists() => 'The buyer asked to give something back. Finish that first.',
            default => null,
        };
    }

    /** Whether a paper for this order exists that still names the old size. */
    public static function hasPaper(ShopOrder $order): bool
    {
        return Tables::ready('shop_documents') && DB::table('shop_documents')->where('order_id', $order->id)->exists();
    }

    /** @return Collection<int, ShopOrderNote> */
    public static function notes(ShopOrder $order): Collection
    {
        return ShopOrderNote::query()->with('user:id,name')->where('order_id', $order->id)->orderByDesc('id')->get();
    }

    /**
     * @param  list<int>  $orders
     * @return Collection<int, list<string>> by order
     */
    public static function tags(array $orders): Collection
    {
        return DB::table('shop_order_tags')->whereIn('order_id', $orders)->orderBy('tag')->get(['order_id', 'tag'])->groupBy('order_id')->map(fn (Collection $rows) => array_values($rows->pluck('tag')->map(fn (mixed $tag) => (string) $tag)->all()));
    }

    /** @return Collection<int, User> who may look after an order, by their number */
    public static function people(): Collection
    {
        return User::query()->where('is_active', true)->where('is_system', false)->where('role', '!=', 'reader')->orderBy('name')->get()->filter(fn (User $u) => $u->canAccess('shop.orders'))->keyBy('id');
    }

    public static function forget(string $emailHash): void
    {
        self::each(fn (\Illuminate\Database\Query\Builder $q) => $q->whereIn('order_id', DB::table('shop_orders')->where('email_hash', $emailHash)->select('id'))->delete());
    }

    /** Notes and tags go after the same time as those about a buyer. */
    public static function prune(): void
    {
        self::each(fn (\Illuminate\Database\Query\Builder $q) => $q->where('created_at', '<', now()->subMonthsNoOverflow(self::NOTES_MONTHS))->delete());
    }

    /** @return array{notes: int, tags: list<string>} */
    public static function kept(string $emailHash): array
    {
        if (! self::ready()) {
            return ['notes' => 0, 'tags' => []];
        }
        $orders = DB::table('shop_orders')->where('email_hash', $emailHash)->select('id');

        return ['notes' => DB::table('shop_order_notes')->whereIn('order_id', clone $orders)->count(),
            'tags' => array_values(DB::table('shop_order_tags')->whereIn('order_id', $orders)->distinct()->orderBy('tag')->pluck('tag')->map(fn (mixed $tag) => (string) $tag)->all())];
    }

    private static function each(callable $do): void
    {
        foreach (self::ready() ? ['shop_order_notes', 'shop_order_tags'] : [] as $table) {
            $do(DB::table($table));
        }
    }

    /** @param  callable(ShopOrder): bool  $do */
    private function change(ShopOrder $order, callable $do): bool
    {
        $done = DB::transaction(fn (): bool => $do($this->lock($order)), 3);
        $order->refresh();

        return $done;
    }

    private function lock(ShopOrder $order): ShopOrder
    {
        return ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private static function refuse(string $field, string $why): ValidationException
    {
        return ValidationException::withMessages([$field => $why]);
    }
}
