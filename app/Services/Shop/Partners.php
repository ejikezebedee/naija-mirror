<?php

namespace App\Services\Shop;

use App\Models\AffiliateCommission;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Models\ShopPartner;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * People who bring buyers: customers who invite a friend, and partners who get a commission. Both are closed until the
 * owner typed his numbers. A commission is only counted here; the owner pays it himself and then writes it down.
 */
final class Partners
{
    public static function ready(): bool
    {
        return Tables::ready('loyalty_entries');
    }

    /** @param  'friend'|'affiliate'  $kind */
    public static function open(string $kind): bool
    {
        if ($kind === ShopPartner::AFFILIATE) {
            return ShopSwitch::Partners->isOn() && self::affiliate()['rate'] !== null && self::ready();
        }

        return ShopSwitch::Invites->isOn() && self::ready() && (self::reward() > 0 || self::friends()['discount'] !== null);
    }

    /** @return array{points: ?int, discount: ?int} */
    public static function friends(): array
    {
        return array_intersect_key((array) Setting::get('shop.friends', []), ['points' => 1, 'discount' => 1]) + ['points' => null, 'discount' => null];
    }

    /** @return array{rate: ?int, days: int, least: array<string, int>, discount: ?int, terms: ?string} */
    public static function affiliate(): array
    {
        return array_intersect_key((array) Setting::get('shop.affiliate', []), ['rate' => 1, 'days' => 1, 'least' => 1, 'discount' => 1, 'terms' => 1]) + ['rate' => null, 'days' => 0, 'least' => [], 'discount' => null, 'terms' => null];
    }

    /** Points for whoever invited a new buyer. */
    public static function reward(): int
    {
        return Loyalty::open() ? (int) self::friends()['points'] : 0;
    }

    /** The partner of a code, when it counts now. */
    public static function byCode(?string $code): ?ShopPartner
    {
        if ($code === null || preg_match(ShopPartner::CODE, $code) !== 1 || ! self::ready()) {
            return null;
        }
        $partner = ShopPartner::query()->where('code', $code)->where('status', ShopPartner::ACTIVE)->first();

        return $partner !== null && self::open($partner->kind) ? $partner : null;
    }

    /** What the owner chose for people who come with such a code. A copy that carries the code, never to be saved. */
    public static function discount(string $code): ?ShopDiscount
    {
        $partner = self::byCode($code);
        $id = $partner === null ? null : ($partner->kind === ShopPartner::FRIEND ? self::friends() : self::affiliate())['discount'];
        $discount = $id === null ? null : ShopDiscount::query()->find($id);
        if ($discount !== null) {
            $discount->code = $code;
        }

        return $discount;
    }

    /**
     * Who brought this buyer: the code they typed, else the link they came through. Nobody brings themselves, not with
     * another email address either while they are signed in.
     */
    public static function brought(string $buyer, ?string $code, ?string $link, ?string $account): ?ShopPartner
    {
        $partner = self::byCode(ShopDiscount::plain($code)) ?? self::byCode($link);

        return $partner === null || in_array($partner->email_hash, [$buyer, $account], true) ? null : $partner;
    }

    /** Whether a code belongs to the buyer or to the account they are signed in with. */
    public static function isOwn(string $code, ?string $buyer, ?string $account): bool
    {
        $partner = self::byCode($code);

        return $partner !== null && in_array($partner->email_hash, [$buyer, $account], true);
    }

    /**
     * Orders this buyer paid before this one. A locking read: it waits for another payment of theirs that is being written
     * and then sees it, so two first orders at one moment do not both count as the first.
     *
     * @return Builder<ShopOrder>
     */
    public static function earlier(ShopOrder $order): Builder
    {
        return ShopOrder::query()->where('email_hash', $order->email_hash)->where('status', '!=', ShopOrder::PENDING)->where('amount_minor', '>', 0)->whereKeyNot($order->id)
            ->where(fn ($q) => $q->where('paid_at', '<', $order->paid_at)->orWhere(fn ($same) => $same->where('paid_at', $order->paid_at)->where('id', '<', $order->id)))->lockForUpdate();
    }

    /** Once a day: invitations whose waiting time is over. A week of days, in case the server was away. */
    public static function payWaiting(): void
    {
        $over = now()->subDays(self::affiliate()['days']);
        ShopOrder::query()->where('status', ShopOrder::PAID)->whereBetween('paid_at', [$over->copy()->subDays(7), $over])->whereIn('partner_id', ShopPartner::query()->where('kind', ShopPartner::FRIEND)->select('id'))
            ->whereNotIn('id', DB::table('loyalty_entries')->where('kind', 'invited')->whereNotNull('order_id')->select('order_id'))->chunkById(200, fn ($orders) => $orders->each(Rewards::settle(...)));
    }

    /** The code of a customer who invites friends. */
    public static function invite(string $customer): ShopPartner
    {
        return ShopPartner::query()->where('email_hash', $customer)->where('kind', ShopPartner::FRIEND)->first()
            ?? ShopPartner::query()->createOrFirst(['email_hash' => $customer, 'kind' => ShopPartner::FRIEND], ['code' => ShopPartner::freeCode(ShopPartner::FRIEND), 'status' => ShopPartner::ACTIVE]);
    }

    /** What a paid or refunded order means for who brought the buyer. */
    public static function settle(ShopOrder $order): void
    {
        $partner = $order->partner_id === null ? null : ShopPartner::query()->find($order->partner_id);
        if ($partner === null) {
            return;
        }
        if ($order->status === ShopOrder::REFUNDED) {
            // Points of an invitation are taken back by Loyalty::settle().
            $commission = AffiliateCommission::query()->where('order_id', $order->id)->lockForUpdate()->first();
            if ($commission !== null && in_array($commission->status, [AffiliateCommission::WAITING, AffiliateCommission::APPROVED, AffiliateCommission::PAID], true)) {
                $commission->update(['status' => $commission->status === AffiliateCommission::PAID ? AffiliateCommission::OWED : AffiliateCommission::REVERSED]);
            }

            return;
        }
        if ($partner->kind === ShopPartner::FRIEND) {
            // They wait as long as a commission, in case the friend sends everything back. payWaiting() comes again.
            $due = $order->paid_at?->copy()->addDays(self::affiliate()['days'])->isFuture() === false;
            if ($due && $order->amount_minor > 0 && self::open(ShopPartner::FRIEND) && self::reward() > 0 && Loyalty::hasAccount($partner->email_hash) && self::earlier($order)->first() === null) {
                Loyalty::write($partner->email_hash, 'invited', self::reward(), $order->id);
            }

            return;
        }
        $rate = self::affiliate()['rate'];
        $base = max(0, $order->items_minor - (int) $order->discount_minor - (int) $order->points_minor);
        if ($rate !== null && self::open(ShopPartner::AFFILIATE) && intdiv($base * $rate, 10000) > 0) {
            AffiliateCommission::query()->createOrFirst(['order_id' => $order->id], ['partner_id' => $partner->id, 'currency' => $order->currency, 'base_minor' => $base, 'rate' => $rate,
                'amount_minor' => intdiv($base * $rate, 10000), 'status' => AffiliateCommission::WAITING, 'due_at' => ($order->paid_at ?? now())->copy()->addDays(self::affiliate()['days'])]);
        }
        // What was paid to the partner already stays as it is.
        $commission = AffiliateCommission::query()->where('order_id', $order->id)->whereIn('status', [AffiliateCommission::WAITING, AffiliateCommission::APPROVED])->lockForUpdate()->first();
        if ($commission !== null && ($kept = Rewards::kept($order, $base)) < $commission->base_minor) {
            $commission->update(['base_minor' => $kept, 'amount_minor' => intdiv($kept * $commission->rate, 10000)]);
        }
    }
}
