<?php

namespace App\Services\Shop;

use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ShopDiscount;
use App\Services\Shop\Shipping\Load;
use App\Support\Money;
use App\Support\Shop;
use App\Support\ShopSwitch;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The one place that works out what a cart costs, from the owner's own numbers. Nothing a browser sends is an amount.
 *
 * One discount counts for an order: the one that saves the buyer most, their code or one that counts by itself. Several
 * count together only when the owner allowed it for each of them, and only when that saves more. Then the buyer's points
 * pay for products that are left. Products never cost less than nothing.
 *
 * @phpstan-type Lines Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}>
 * @phpstan-type Choices array{method?: array<string, string>, wrap?: bool, code?: ?string, points?: bool, link?: ?string, place?: array{country: string, region: string}, collect?: ?string, company?: bool}
 */
final class Totals
{
    /** @var Collection<int, ShopDiscount>|null those that count without a code */
    private ?Collection $automatic = null;

    /** @var array<string, ShopDiscount|null> */
    private array $codes = [];

    /**
     * @param  Lines  $lines
     * @param  string  $currency  the one that is charged (Shop::chargeCurrency)
     * @param  Choices  $choices
     * @param  string|null  $buyer  the hash of their email address, when it is known
     * @param  list<int>  $except  orders of the same visitor that do not count against a discount's limit
     * @param  int  $points  how many of their points the buyer may use now (Loyalty::available)
     * @param  string|null  $country  where the parcel goes, when it is known; a rule for a country looks at this, not at the zone
     * @param  string|null  $account  the account the buyer is signed in with; it can have another address than the order
     * @param  int|null  $own  the order these numbers are for, when it is there already
     */
    public function of(Collection $lines, string $currency, ?string $zone, array $choices = [], ?string $buyer = null, array $except = [], int $points = 0, ?string $country = null, ?string $account = null, ?int $own = null): Quote
    {
        $items = $this->sum($lines, $currency);
        $ways = $zone === null ? [] : Shop::offers($zone, $currency, $lines->pluck('product'), Load::grams($lines));
        $method = $ways[$choices['method'][$zone ?? ''] ?? ''] ?? null;
        // In a zone of the owner the first way is the usual one, and it has a name.
        $first = $zone === null || Shop::isUsual($zone) ? null : (reset($ways) ?: throw new LogicException('There is no price for this place.'));
        $usual = $method === null || $method === $first;
        $method ??= $first;
        $delivery = $method !== null ? $method['prices'][$currency] : ($zone === null ? 0 : (int) Shop::deliveryFee($zone, $currency));
        $freeFrom = $zone === null || $delivery === 0 ? null : ($first === null ? ($usual ? Shop::freeFrom($zone, $currency) : null) : ($method['free_from'][$currency] ?? null));
        if ($freeFrom !== null && $items >= $freeFrom) {
            [$delivery, $freeFrom] = [0, null];
        }
        [$counted, $problem, $hint] = [[], null, null];
        // The cart knows only the usual two zones; anything else says nothing about the country.
        $place = $country !== null ? ($country === 'NG' ? ShopDiscount::HOME : ShopDiscount::ABROAD) : [Shop::HOME => ShopDiscount::HOME, Shop::ABROAD => ShopDiscount::ABROAD][$zone ?? ''] ?? null;
        // A company pays the owner's price for it: no discount or points of the shop on top, and its own smallest order.
        $company = $choices['company'] ?? false;
        if (! $company && ShopDiscount::ready() && ShopSwitch::Discounts->isOn()) {
            foreach ($this->automatic ??= ShopDiscount::query()->whereNull('code')->on()->orderBy('id')->get() as $discount) {
                $try = $this->saves($discount, $lines, $items, $currency, $zone, $place, $usual ? $delivery : 0, $buyer, $except);
                if (is_int($try) && $try > 0 && $discount->first_order && $buyer === null) {
                    // Nothing is promised to someone who may have bought before.
                    $hint ??= 'First order? “'.$discount->label().'” comes off when you continue with your email address.';
                } elseif (is_int($try) && $try > 0 && ! $discount->isPromised($buyer, $own)) {
                    $counted[] = [$discount, $try];
                }
            }
            $code = ShopDiscount::plain($choices['code'] ?? null);
            // A code that came with a link was not typed by anybody: when it does not fit it simply does not count.
            $link = $code !== null && $code === ($choices['link'] ?? null);
            if ($code !== null) {
                $discount = $this->byCode($code);
                $try = $discount === null ? 'The code '.$code.' is not valid.'
                    : (Partners::isOwn($code, $buyer, $account) ? 'The code '.$code.' is yours. It is for other people.'
                    : ($discount->kind === 'delivery' && ! $usual ? 'The code '.$code.' makes the usual delivery free. Choose '.($first['name'] ?? 'the usual delivery').' to use it.'
                        : $this->saves($discount, $lines, $items, $currency, $zone, $place, $delivery, $buyer, $except)));
                if (is_string($try)) {
                    $problem = $link ? null : $try;
                } elseif ($discount !== null && $try > 0 && ! ($link && $discount->isPromised($buyer, $own))) {
                    $counted[] = [$discount, $try];
                }
            }
        }
        $counted = $this->best($counted, $items);
        $isDelivery = collect($counted)->contains(fn (array $one) => $one[0]->kind === 'delivery');
        $off = array_sum(array_map(fn (array $one) => $one[0]->kind === 'delivery' ? 0 : $one[1], $counted));
        $worth = $points > 0 && ! $company ? (int) Loyalty::worth($currency) : 0;
        $points = $worth === 0 ? 0 : min($points, intdiv($items - $off, $worth));
        $points = $points < Loyalty::least() ? 0 : $points;
        $smallest = $company ? null : Shop::smallest($currency);

        return new Quote($currency, $items, $counted[0][0] ?? null, $off, $isDelivery ? 0 : $delivery, $method['name'] ?? null,
            $zone === null ? null : ($first === null ? $method['days'] ?? Shop::standardDays($zone) : $method['days']), $zone !== null && ($choices['wrap'] ?? false) ? Shop::wrapPrice($currency) : null,
            $problem, $smallest !== null && $items > 0 && $items < $smallest ? $smallest : null, $freeFrom, $counted, $hint, $points, $points * $worth);
    }

    /**
     * The one that saves most, or those that may count together when they save more. An earlier one wins a tie.
     *
     * @param  list<array{0: ShopDiscount, 1: int}>  $counted
     * @return list<array{0: ShopDiscount, 1: int}>
     */
    private function best(array $counted, int $items): array
    {
        $one = $together = $seen = [];
        [$left, $delivery] = [$items, false];
        foreach ($counted as [$discount, $saves]) {
            // One that counts by itself can also be what a partner's buyers get.
            if (isset($seen[$discount->id])) {
                continue;
            }
            $seen[$discount->id] = true;
            if ($one === [] || $saves > $one[0][1]) {
                $one = [[$discount, $saves]];
            }
            $free = $discount->kind === 'delivery';
            $saves = $free ? $saves : min($saves, $left);
            if (! $discount->stacks || $saves === 0 || ($free && $delivery)) {
                continue;
            }
            $together[] = [$discount, $saves];
            [$left, $delivery] = [$free ? $left : $left - $saves, $delivery || $free];
        }

        return array_sum(array_column($together, 1)) > ($one[0][1] ?? 0) ? $together : $one;
    }

    /**
     * Whether the way that counts for this cart also has a price in another currency, only to read it there.
     *
     * @param  Lines  $lines
     * @param  Choices  $choices
     */
    public function reads(Collection $lines, string $charged, string $read, string $zone, array $choices): bool
    {
        $ways = Shop::offers($zone, $charged, $lines->pluck('product'), Load::grams($lines));
        $way = $ways[$choices['method'][$zone] ?? ''] ?? (Shop::isUsual($zone) ? null : (reset($ways) ?: null));

        return $way === null ? Shop::deliveryFee($zone, $read) !== null : isset($way['prices'][$read]);
    }

    /** The tax inside an amount, for a rate in hundredths of a percent. */
    public static function taxIn(int $amount, int $rate): int
    {
        return \App\Support\Share::part($amount, $rate, 10000 + $rate);
    }

    /** The discount of a code: the owner's own code, or the one he chose for people who come with a partner's or a friend's code. */
    public function byCode(string $code): ?ShopDiscount
    {
        return $this->codes[$code] ??= ShopDiscount::query()->where('code', $code)->first() ?? Partners::discount($code);
    }

    /**
     * @param  Lines  $lines
     * @param  list<int>  $except
     * @param  'home'|'abroad'|null  $place  the part of the world the parcel goes to, when it is known
     * @return int|string what it takes off, or why it does not count
     */
    private function saves(ShopDiscount $discount, Collection $lines, int $items, string $currency, ?string $zone, ?string $place, int $delivery, ?string $buyer, array $except): int|string
    {
        $code = 'The code '.$discount->label();
        if (! $discount->runs()) {
            return $code.' is not valid.';
        }
        $its = $lines->filter(fn (array $line) => $discount->isFor($line['product']));
        $for = $this->sum($its, $currency);
        if ($for === 0) {
            return $code.' is for other products.';
        }
        if ($discount->minimum !== null) {
            $least = $discount->minimum[$currency] ?? null;
            if ($least === null || $items < $least) {
                return $least === null ? $code.' does not count in '.Shop::currencyName($currency).'.' : $code.' needs an order of '.Money::label($least, $currency).' or more, without delivery.';
            }
        }
        if ($discount->kind === 'amount' && ! isset($discount->amounts[$currency])) {
            return $code.' does not count in '.Shop::currencyName($currency).'.';
        }
        if ($discount->kind === 'delivery' && $zone === null) {
            return $code.' is for orders we send by post.';
        }
        if ($discount->zone !== null && ($zone === null || $discount->zone !== $place)) {
            return $zone === null ? $code.' is for orders we send by post.' : $code.' is only for orders '.($discount->zone === ShopDiscount::HOME ? 'in Nigeria.' : 'to other countries.');
        }
        $needs = max((int) $discount->min_pieces, $discount->kind === 'buy_get' ? (int) $discount->buy_pieces + (int) $discount->get_pieces : 0);
        if ($needs > (int) $its->sum('quantity')) {
            return $code.' needs '.$needs.' of its products in the cart.';
        }
        if ($discount->isTooLate($buyer, $except)) {
            return $code.' is only for a first order.';
        }
        if ($discount->isUsedUp($buyer, $except)) {
            return $code.' cannot be used any more, or not with this email address.';
        }

        return match ($discount->kind) {
            'percent' => intdiv($for * min(100, (int) $discount->percent), 100),
            'amount' => min($for, $discount->amounts[$currency]),
            'delivery' => $delivery,
            'buy_get' => $this->cheapest($discount, $its, $currency),
        };
    }

    /**
     * "Buy 2, get 1": of every three pieces the cheapest one costs less, and that is one of the cheapest in the whole cart.
     *
     * @param  Lines  $lines
     */
    private function cheapest(ShopDiscount $discount, Collection $lines, string $currency): int
    {
        $lines = $lines->filter(fn (array $line) => (int) $line['product']->priceIn($currency) > 0)->sortBy(fn (array $line) => $line['product']->priceIn($currency));
        $left = intdiv((int) $lines->sum('quantity'), max(1, (int) $discount->buy_pieces + (int) $discount->get_pieces)) * (int) $discount->get_pieces;
        $price = 0;
        foreach ($lines as $line) {
            $price += min($left, $line['quantity']) * (int) $line['product']->priceIn($currency);
            $left -= min($left, $line['quantity']);
        }

        return intdiv($price * min(100, $discount->percent ?? 100), 100);
    }

    /** @param  Lines  $lines */
    private function sum(Collection $lines, string $currency): int
    {
        return (int) $lines->sum(fn (array $line) => (int) $line['product']->priceIn($currency) * $line['quantity']);
    }
}
