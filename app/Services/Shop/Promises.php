<?php

namespace App\Services\Shop;

use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Support\ShopSwitch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** What takes money off an order (discounts and points), checked once more under a lock before anyone pays or gets it free. */
final class Promises
{
    /**
     * Asked before a transaction starts: inside one the first reads must be the locks, or the others see the past.
     *
     * @return list<int> the discounts that counted for an order
     */
    public static function of(ShopOrder $order): array
    {
        $ids = $order->discount_id !== null && ShopDiscount::hasMore() ? DB::table('shop_order_discounts')->where('order_id', $order->id)->pluck('discount_id')->all() : [];

        return array_values(array_unique(array_map('intval', array_filter([$order->discount_id, ...$ids]))));
    }

    /**
     * Always in the same order, so two orders never wait for each other.
     *
     * @param  list<int>  $ids
     * @param  string|null  $points  the customer whose points are used
     * @return Collection<int, ShopDiscount>
     */
    public static function lock(array $ids, ?string $points): Collection
    {
        $locked = $ids === [] ? new Collection : ShopDiscount::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        if ($points !== null) {
            DB::table('reader_profiles')->where('email_hash', $points)->lockForUpdate()->first();
        }

        return $locked;
    }

    /**
     * @param  Collection<int, ShopDiscount>  $locked
     * @param  list<int>  $ids
     * @param  list<int>  $except  whose use of the discounts does not count
     * @param  int|null  $own  the order that asks for the points
     */
    public static function good(Collection $locked, array $ids, string $buyer, array $except, int $points, ?int $own = null): bool
    {
        if ($ids !== [] && ($locked->count() < count($ids) || ! ShopSwitch::Discounts->isOn())) {
            return false;
        }

        return $locked->every(fn (ShopDiscount $one) => $one->runs() && ! $one->isTooLate($buyer, $except) && ! $one->isUsedUp($buyer, $except))
            && ($points === 0 || $points <= Loyalty::available($buyer, $own));
    }

    /**
     * Why a discount that is only for one order cannot count for this one, in words for the buyer.
     *
     * @param  Collection<int, ShopDiscount>  $locked
     */
    public static function elsewhere(Collection $locked, string $buyer, ?int $own = null): ?string
    {
        $one = $locked->first(fn (ShopDiscount $one) => $one->isPromised($buyer, $own));

        return $one === null ? null : 'You opened the payment page of another order with the discount “'.$one->name.'”, and it is for one order. Nothing was charged. Pay for that order, or order again without the discount.';
    }

    /**
     * What the order keeps about points and about who brought the buyer.
     *
     * @param  array{choices?: array{code?: ?string}, partner?: ?string, account?: ?string}  $more
     * @return array<string, mixed>
     */
    public static function columns(Quote $quote, array $more, string $buyer): array
    {
        return Loyalty::ready() ? ['points_used' => $quote->points, 'points_minor' => $quote->pointsOff, 'partner_id' => Partners::brought($buyer, $more['choices']['code'] ?? null, $more['partner'] ?? null, $more['account'] ?? null)?->id] : [];
    }

    /** What each discount took off, when several counted. */
    public static function write(ShopOrder $order, Quote $quote): void
    {
        if (count($quote->counted) > 1 && ShopDiscount::hasMore()) {
            DB::table('shop_order_discounts')->insert(array_map(fn (array $one) => ['order_id' => $order->id, 'discount_id' => $one[0]->id, 'name' => $one[0]->label(), 'minor' => $one[1]], $quote->counted));
        }
    }
}
