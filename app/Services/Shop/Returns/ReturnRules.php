<?php

namespace App\Services\Shop\Returns;

use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\Shop\Shipping\Parcels;

/** The owner's own rules for returns. What is empty is promised to nobody, and nothing here says no by itself. */
final class ReturnRules
{
    public const KEY = 'shop.returns';

    public const EMPTY = ['days' => null, 'pays' => null, 'pays_fault' => null, 'address' => null, 'own' => null, 'files' => null];

    public const PAYS = ['buyer' => 'The buyer', 'shop' => 'You'];

    /** @return array{days: int|null, pays: string|null, pays_fault: string|null, address: string|null, own: string|null, files: string|null} */
    public static function all(): array
    {
        return array_replace(self::EMPTY, (array) Setting::get(self::KEY, []));
    }

    /** What a line is. A shirt from the studio only counts as "own" when the buyer's own design is on it. @return 'own'|'file'|'usual' */
    public static function sort(ShopOrderItem $item): string
    {
        return match (true) {
            $item->artwork_id !== null => 'own',
            $item->product !== null && ! $item->product->isPosted() => 'file',
            default => 'usual',
        };
    }

    /** The day the last parcel arrived, when somebody wrote it down. */
    public static function arrived(ShopOrder $order): ?\Illuminate\Support\Carbon
    {
        return ! Parcels::ready() ? null : $order->shipments()->where('status', Shipment::DELIVERED)->orderByDesc('delivered_at')->first()?->delivered_at;
    }

    /** Whether today is within the owner's days; null when there is no number or nobody knows the day of arrival. */
    public static function inTime(ShopOrder $order): ?bool
    {
        $days = self::all()['days'];
        if ($days === null || ($order->needs_delivery && $order->shipping_state !== 'delivered')) {
            return $days === null || $order->sent_at !== null ? null : true;
        }
        $from = $order->needs_delivery ? self::arrived($order) : $order->paid_at;

        return $from === null ? null : now()->lte($from->copy()->addDays($days)->endOfDay());
    }

    public static function pays(bool $fault): ?string
    {
        return self::all()[$fault ? 'pays_fault' : 'pays'];
    }
}
