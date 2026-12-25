<?php

namespace App\Services\Shop;

use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Services\Shop\Payments\Attempts;

/** Points and commissions follow the state of an order, wherever it changes. Doing it twice changes nothing. */
final class Rewards
{
    public static function settle(ShopOrder $order): void
    {
        if ($order->status === ShopOrder::PENDING || ! Loyalty::ready()) {
            return;
        }
        // A payment or a refund never fails because of its points; catchUp() tries again.
        History::write(function () use ($order): void {
            // As it is now, and alone: another refund may have ended the order since the caller read it.
            $now = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($now !== null) {
                Loyalty::settle($now);
                Partners::settle($now);
            }
        });
    }

    /** What is left of a number when only a part of the order's money went back: the same part of it goes. */
    public static function kept(ShopOrder $order, int $of): int
    {
        $back = $order->amount_minor > 0 && Attempts::ready() ? (int) ShopRefund::query()->where('order_id', $order->id)->where('extra', false)->where('state', ShopRefund::DONE)->sum('amount_minor') : 0;

        return $back === 0 ? $of : (int) floor(round($of * max(0, $order->amount_minor - $back) / $order->amount_minor, 4));
    }

    /** Once a day, for orders whose points could not be written when they changed. */
    public static function catchUp(): void
    {
        if (Loyalty::ready()) {
            $since = now()->subDays(3);
            // A part that goes back does not change the order itself.
            ShopOrder::query()->where('status', '!=', ShopOrder::PENDING)->where(fn ($q) => $q->where('updated_at', '>=', $since)
                ->when(Attempts::ready(), fn ($q) => $q->orWhereIn('id', ShopRefund::query()->where('state', ShopRefund::DONE)->where('done_at', '>=', $since)->select('order_id'))))->chunkById(200, fn ($orders) => $orders->each(self::settle(...)));
            Partners::payWaiting();
        }
    }
}
