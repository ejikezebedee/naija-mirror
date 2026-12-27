<?php

namespace App\Services\Shop\Suppliers;

use App\Models\ProductionJob;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\SupplyEvent;
use App\Models\User;
use App\Services\Shop\Stock;
use App\Support\ShopSwitch;
use App\Support\Tables;

/** What the supplier orders and the production jobs share. */
final class Supply
{
    /** False between the start of a new release and its database change. */
    public static function ready(): bool
    {
        return Stock::hasBook() && Tables::ready('supply_events');
    }

    public static function isOn(): bool
    {
        return ShopSwitch::Supply->isOn() && self::ready();
    }

    /**
     * Pieces of an order that are not on our shelf, because a supplier makes them, has them, or sends them to the buyer.
     *
     * @return array<int, int> by order line
     */
    public static function away(ShopOrder $order): array
    {
        return self::ready() ? SupplierOrderLine::query()->whereNotNull('item_id')->whereHas('supplierOrder', fn ($q) => $q->where('order_id', $order->id)->whereNotIn('status', SupplierOrder::ENDED)
            ->whereNot(fn ($q) => $q->where('ship_to', 'shop')->where('status', 'arrived')))->get()->groupBy('item_id')->map(fn ($lines) => (int) $lines->sum('quantity'))->all() : [];
    }

    /**
     * What suppliers or the workshop still do for pieces of this order that nobody wants any more.
     *
     * @return list<array{0: string, 1: string}> what it is, and its page
     */
    public static function toStop(ShopOrder $order): array
    {
        $items = self::ready() ? $order->items()->where('stopped', '>', 0)->pluck('id')->all() : [];
        if ($items === []) {
            return [];
        }
        $orders = SupplierOrder::query()->with('supplier')->where('order_id', $order->id)->whereNotIn('status', [...SupplierOrder::ENDED, 'arrived'])->whereHas('lines', fn ($q) => $q->whereIn('item_id', $items))->orderBy('id')->get()
            ->map(fn (SupplierOrder $one) => [$one->number().' ('.$one->supplier->name.')', route('admin.shop.supplier-orders.show', $one)]);
        $jobs = ProductionJob::query()->whereIn('item_id', $items)->whereNull('supplier_order_id')->whereIn('status', ProductionJob::OPEN)->orderBy('id')->get()
            ->map(fn (ProductionJob $one) => [$one->number().' ('.$one->maker().')', route('admin.shop.production.show', $one)]);

        return [...$orders->all(), ...$jobs->all()];
    }

    /** The supplier a signed-in person works for; null for everybody else. */
    public static function supplierOf(?User $user): ?Supplier
    {
        return $user !== null && $user->canAccess('shop.supplier') && self::ready()
            ? Supplier::query()->whereNull('archived_at')->whereHas('people', fn ($q) => $q->whereKey($user->id))->first() : null;
    }

    /** The number of a parcel leads to the buyer's address, so it goes when the address goes: 13 months after the payment. */
    public static function prune(): void
    {
        if (self::ready()) {
            $old = SupplierOrder::query()->whereIn('order_id', ShopOrder::query()->select('id')->where('paid_at', '<', now()->subMonthsNoOverflow(13)));
            (clone $old)->whereNotNull('tracking')->update(['tracking' => null]);
            SupplyEvent::query()->whereIn('supplier_order_id', $old->select('id'))->where('event', 'dispatched')->whereNotNull('note')->update(['note' => null]);
        }
    }

    public static function note(SupplierOrder|ProductionJob $about, string $event, ?User $user, ?string $note = null): void
    {
        SupplyEvent::query()->create([$about instanceof SupplierOrder ? 'supplier_order_id' : 'job_id' => $about->id, 'event' => $event, 'note' => $note, 'user_id' => $user?->id]);
    }

    /** What all supplier orders for one customer's order may cost together without the owner's own yes; null = he approves every one. */
    public static function limit(string $currency): ?int
    {
        $limits = Setting::get('shop.supply_limit', []);

        return isset($limits[$currency]) ? (int) $limits[$currency] : null;
    }

    /** Where suppliers send what comes to the owner first. */
    public static function address(): ?string
    {
        $address = Setting::get('shop.supply_address');

        return is_string($address) && $address !== '' ? $address : null;
    }
}
