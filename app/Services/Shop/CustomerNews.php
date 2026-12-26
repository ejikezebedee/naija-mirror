<?php

namespace App\Services\Shop;

use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\ShopTicket;
use App\Services\Shop\Care\Tickets;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Support\Money;
use App\Support\Tables;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** What happened lately to a buyer's orders, read from the orders themselves: nothing is stored for it. */
final class CustomerNews
{
    /** Days something counts as new. */
    private const DAYS = 60;

    /** @return Collection<int, array{on: Carbon, text: string, about: string, url: string}> newest first */
    public static function of(string $reader, int $most = 6): Collection
    {
        if (! Tables::ready('shop_orders')) {
            return collect();
        }
        $orders = ShopOrder::query()->where('email_hash', $reader)->where('status', '!=', ShopOrder::PENDING)->latest('paid_at')->limit(50)->get()->keyBy('id');
        $news = collect();
        $add = function (?Carbon $on, string $text, ShopOrder $order, ?string $url = null) use ($news): void {
            if ($on !== null) {
                $news->push(['on' => $on, 'text' => $text, 'about' => 'Order '.$order->number(), 'url' => $url ?? route('shop.order', $order->uuid)]);
            }
        };
        foreach ($orders as $order) {
            $add($order->paid_at, $order->amount_minor > 0 ? 'We got your payment.' : 'We got your order.', $order);
        }
        foreach (Parcels::ready() ? Shipment::query()->whereIn('order_id', $orders->keys())->get() : [] as $parcel) {
            $order = $orders[$parcel->order_id];
            $add($parcel->sent_at, $order->pickup === null ? 'Your parcel was sent.' : 'Your order is ready to collect.', $order);
            $add($parcel->status === Shipment::DELIVERED ? $parcel->delivered_at : null, $order->pickup === null ? 'Your parcel was delivered.' : 'You collected your order.', $order);
        }
        foreach (Attempts::ready() ? ShopRefund::query()->whereIn('order_id', $orders->keys())->where('state', ShopRefund::DONE)->get() : [] as $refund) {
            $add($refund->done_at, 'We sent money back to you: '.Money::label($refund->amount_minor, $refund->currency).'.', $orders[$refund->order_id]);
        }
        foreach (Returns::ready() ? ShopReturn::query()->with('refund')->whereIn('order_id', $orders->keys())->get() : [] as $return) {
            $add($return->updated_at, $return->said(), $orders[$return->order_id], route('shop.return.show', [$orders[$return->order_id]->uuid, $return->uuid]));
        }
        foreach (Tickets::ready() ? ShopTicket::query()->where('email_hash', $reader)->where('status', ShopTicket::WAITING)->get() : [] as $ticket) {
            $news->push(['on' => $ticket->last_message_at, 'text' => 'We answered your message.', 'about' => $ticket->number, 'url' => route('shop.ticket', $ticket->uuid)]);
        }

        return $news->filter(fn (array $one) => $one['on']->gt(now()->subDays(self::DAYS)))->sortByDesc('on')->take($most)->values();
    }
}
