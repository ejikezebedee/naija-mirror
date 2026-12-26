<?php

namespace App\Services\Shop;

use App\Models\Setting;
use App\Models\ShopOrder;
use App\Support\Money;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Points for customers with an account. Closed until the owner typed how much to spend for one point. Points come and go
 * only through the book (loyalty_entries); an order writes each kind of line once, however often it is looked at.
 *
 * An order's points leave the book when its payment page opens, not when it is paid: a page that was opened can be paid
 * hours later. They come back only when the payment company says that this payment cannot succeed (ShopCheckout::close).
 */
final class Loyalty
{
    /** What the customer reads for each kind of line. */
    public const KINDS = ['earned' => 'Points for an order', 'used' => 'Used to pay', 'given_back' => 'Given back after a refund', 'taken_part' => 'Less, because a part of the money went back', 'taken_back' => 'Taken back after a refund',
        'invited' => 'A friend you invited bought something', 'uninvited' => 'Your friend’s order was refunded', 'expired' => 'Not used in time', 'changed' => 'Changed by us'];

    /** What a refund does to the lines of an order. */
    private const BACK = ['earned' => 'taken_back', 'used' => 'given_back', 'invited' => 'uninvited'];

    public static function ready(): bool
    {
        return Tables::ready('loyalty_entries');
    }

    public static function open(): bool
    {
        return ShopSwitch::Points->isOn() && self::rules()['every'] !== [] && self::ready();
    }

    /** @return array{every: array<string, int>, worth: array<string, int>, least: ?int, months: ?int, since: ?string} */
    public static function rules(): array
    {
        return array_intersect_key((array) Setting::get('shop.loyalty', []), ['every' => 1, 'worth' => 1, 'least' => 1, 'months' => 1, 'since' => 1]) + ['every' => [], 'worth' => [], 'least' => null, 'months' => null, 'since' => null];
    }

    /** What one point pays in this currency, or null when points pay nothing there. */
    public static function worth(string $currency): ?int
    {
        return self::open() ? (self::rules()['worth'][$currency] ?? null) : null;
    }

    public static function least(): int
    {
        return (int) self::rules()['least'];
    }

    public static function balance(string $customer): int
    {
        return self::ready() ? (int) DB::table('loyalty_entries')->where('email_hash', $customer)->sum('points') : 0;
    }

    /**
     * What this customer can use now.
     *
     * @param  int|null  $own  the order that asks: what it took already is still its own
     */
    public static function available(string $customer, ?int $own = null): int
    {
        if (! self::open()) {
            return 0;
        }

        return max(0, self::balance($customer) - ($own === null ? 0 : (int) self::taken($own)->sum('points')));
    }

    /** Whether points of this customer are kept for an order that is not paid yet. */
    public static function held(string $customer): bool
    {
        return self::ready() && DB::table('loyalty_entries')->where('loyalty_entries.email_hash', $customer)->where('kind', 'used')->whereIn('order_id', ShopOrder::query()->where('status', ShopOrder::PENDING)->select('id'))->exists();
    }

    /** The payment page opens. The customer's row is locked, and available() was asked. */
    public static function hold(ShopOrder $order): void
    {
        self::write($order->email_hash, 'used', -$order->points_used, $order->id);
    }

    /** This order will not be paid. */
    public static function release(ShopOrder $order): void
    {
        self::taken($order->id)->delete();
    }

    /**
     * The order is paid now. Normally its points left the book already; if they came back meanwhile they are taken again.
     *
     * @return bool false when they are gone: another order was paid with them
     */
    public static function take(ShopOrder $order): bool
    {
        if (self::taken($order->id)->exists() || ! self::hasAccount($order->email_hash)) {
            return true;
        }
        $left = max(0, self::balance($order->email_hash));
        if ($left > 0) {
            self::write($order->email_hash, 'used', -min($left, $order->points_used), $order->id);
        }

        return $left >= $order->points_used;
    }

    private static function taken(int $order): \Illuminate\Database\Query\Builder
    {
        return DB::table('loyalty_entries')->where('order_id', $order)->where('kind', 'used');
    }

    /** Somebody who deleted their account has no points, and nothing brings any back. */
    public static function hasAccount(string $customer): bool
    {
        return DB::table('reader_profiles')->where('email_hash', $customer)->exists();
    }

    /** @return Collection<int, \stdClass> */
    public static function book(string $customer, int $most = 50): Collection
    {
        return self::ready() ? DB::table('loyalty_entries')->where('email_hash', $customer)->orderByDesc('id')->limit($most)->get() : collect();
    }

    /** "1 point for every ₦1,000", in each currency the owner filled in. */
    public static function earningText(): string
    {
        return '1 point for every '.collect(self::rules()['every'])->map(fn (int $minor, string $code) => Money::label($minor, $code))->join(', ', ' or ').' you pay for products';
    }

    public static function worthText(): ?string
    {
        return self::rules()['worth'] === [] ? null : 'One point pays '.collect(self::rules()['worth'])->map(fn (int $minor, string $code) => Money::label($minor, $code))->join(', ', ' or ');
    }

    /** What a paid or refunded order means for its buyer's points. */
    public static function settle(ShopOrder $order): void
    {
        if ($order->status === ShopOrder::REFUNDED) {
            // Lines of a deleted account are deleted, so there is nothing to turn back.
            foreach (DB::table('loyalty_entries')->where('order_id', $order->id)->whereIn('kind', array_keys(self::BACK))->get() as $line) {
                $less = $line->kind === 'earned' ? (int) DB::table('loyalty_entries')->where('order_id', $order->id)->where('kind', 'taken_part')->value('points') : 0;
                self::write($line->email_hash, self::BACK[$line->kind], -(int) $line->points - $less, $order->id);
            }

            return;
        }
        if (! self::hasAccount($order->email_hash)) {
            return;
        }
        if ($order->points_used > 0 && ! $order->points_short) {
            self::write($order->email_hash, 'used', -$order->points_used, $order->id);
        }
        $every = self::open() ? (self::rules()['every'][$order->currency] ?? null) : null;
        $since = self::rules()['since'];
        if ($every !== null && ! Wholesale\Companies::isOrder($order->id) && ($since === null || $order->paid_at?->lt($since) !== true)) {
            $points = intdiv(max(0, $order->items_minor - (int) $order->discount_minor - (int) $order->points_minor), $every);
            if ($points > 0) {
                self::write($order->email_hash, 'earned', $points, $order->id);
            }
        }
        // Points that paid a part come back only with the whole order; those the order earned get fewer with every part.
        $earned = (int) DB::table('loyalty_entries')->where('order_id', $order->id)->where('kind', 'earned')->value('points');
        $less = Rewards::kept($order, $earned) - $earned;
        if ($less < 0) {
            self::write($order->email_hash, 'taken_part', $less, $order->id);
            DB::table('loyalty_entries')->where('order_id', $order->id)->where('kind', 'taken_part')->update(['points' => $less]);
        }
    }

    public static function write(string $customer, string $kind, int $points, ?int $order = null, ?string $note = null, ?int $user = null): void
    {
        DB::table('loyalty_entries')->insertOrIgnore(['email_hash' => $customer, 'kind' => $kind, 'points' => $points, 'order_id' => $order, 'note' => $note, 'user_id' => $user, 'created_at' => now()]);
    }

    /** Points nobody touched for the owner's number of months. */
    public static function expire(): int
    {
        $months = self::rules()['months'];
        if ($months === null || ! self::open()) {
            return 0;
        }
        $old = DB::table('loyalty_entries')->groupBy('email_hash')->selectRaw('email_hash, SUM(points) AS left_over')->havingRaw('SUM(points) > 0 AND MAX(created_at) < ?', [now()->subMonths($months)->toDateTimeString()])->get();
        foreach ($old as $one) {
            self::write($one->email_hash, 'expired', -(int) $one->left_over);
        }

        return $old->count();
    }
}
