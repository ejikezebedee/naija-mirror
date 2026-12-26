<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Services\Membership\PaymentGateway;
use App\Services\Shop\Shipping\Zones;

/**
 * What the shop's pages need to know: which currencies can be charged, and what delivery costs. The owner types every
 * price in every currency; the site never converts one into another.
 */
final class Shop
{
    public const HOME = 'home';

    public const ABROAD = 'abroad';

    private const NOT_COUNTRIES = ['AC', 'CP', 'CQ', 'DG', 'EA', 'EU', 'EZ', 'IC', 'QO', 'TA', 'UN', 'XA', 'XB', 'ZZ'];

    public const CLOSED = 'shop.closed_countries';

    public static function enabled(): bool
    {
        return Rooms::shopEnabled() && Tables::ready('shop_orders');
    }

    /** The same payment company as membership (config membership.gateway). */
    public static function gateway(): ?PaymentGateway
    {
        return Members::gateway();
    }

    /** @return list<string> what can really be charged now */
    public static function takes(): array
    {
        return array_values(array_diff(self::gateway()?->currencies() ?? [], Members::chargesDollars() ? [] : ['USD']));
    }

    /**
     * The currency charged to a buyer who chose this one: the same if the payment company takes it, else dollars, else
     * naira, and only one in which the owner priced everything in the cart (and its delivery). The page says so first.
     *
     * @param  iterable<Product>  $products
     * @param  int|null  $grams  how heavy it is, where a price depends on it (Load::grams)
     */
    public static function chargeCurrency(string $chosen, iterable $products, ?string $zone = null, ?int $grams = null): ?string
    {
        $products = collect($products);
        if ($zone === null && $products->every(fn (Product $p) => $p->isFree())) {
            return $chosen;
        }
        // What goes abroad is paid in dollars; naira only while nothing else can be charged.
        foreach ($zone !== null && self::isAbroad($zone) && $chosen === 'NGN' ? ['USD', 'NGN'] : [$chosen, 'USD', 'NGN'] as $currency) {
            if (in_array($currency, self::takes(), true) && $products->every(fn (Product $p) => $p->priceIn($currency) !== null)
                && ($zone === null || self::deliveryFee($zone, $currency, $grams) !== null)) {
                return $currency;
            }
        }

        return null;
    }

    /**
     * The currencies a buyer of these products can choose, dollars first.
     *
     * @param  iterable<Product>  $products
     * @return list<string>
     */
    public static function currencies(iterable $products): array
    {
        $products = collect($products);

        return array_values(array_filter(array_keys(Money::WORLD), fn (string $c) => $products->every(fn (Product $p) => $p->priceIn($c) !== null) && self::chargeCurrency($c, $products) !== null));
    }

    /** For one order, whatever its size; null when the owner set none: the shop then does not deliver there. */
    public static function deliveryFee(string $zone, string $currency, ?int $grams = null): ?int
    {
        if (! self::isUsual($zone)) {
            return array_values(Zones::ways($zone, [$currency], $grams))[0]['prices'][$currency] ?? null;
        }
        $fee = Setting::get('shop.delivery', [])[$zone][$currency] ?? null;

        return is_int($fee) ? $fee : null;
    }

    public static function delivers(?string $zone = null): bool
    {
        $own = array_filter(Zones::all(), fn (array $z) => ! $z['blocked']);

        return collect($zone === null ? self::zones() : [$zone])
            ->contains(fn (string $z) => collect(self::takes())->contains(fn (string $c) => self::isUsual($z) ? self::deliveryFee($z, $c) !== null
                : isset(Zones::points()[$z]['prices'][$c]) || collect($own[$z]['methods'] ?? [])->contains(fn (array $m) => collect($m['steps'])->contains(fn (array $s) => isset($s['prices'][$c])))));
    }

    /** Which prices count for an address: a zone of the owner (Zones), or the usual ones. */
    public static function zone(string $country, ?string $region = null): string
    {
        return Zones::at($country, $region) ?? ($country === 'NG' ? self::HOME : self::ABROAD);
    }

    /** @return list<string> every place with its own delivery price: the usual two, the owner's zones, and where buyers collect */
    public static function zones(): array
    {
        return [self::HOME, self::ABROAD, ...array_keys(Zones::all()), ...array_keys(Zones::points())];
    }

    public static function isUsual(string $zone): bool
    {
        return $zone === self::HOME || $zone === self::ABROAD;
    }

    public static function isAbroad(string $zone): bool
    {
        return $zone === self::ABROAD || (! self::isUsual($zone) && Zones::isAbroad($zone));
    }

    /** "Delivery in Nigeria", "Delivery to Ghana", "Collect it: Example desk"; with $total "Total in Nigeria". */
    public static function placeLabel(string $zone, bool $total = false): string
    {
        return match (true) {
            $zone === self::HOME => $total ? 'Total in Nigeria' : 'Delivery in Nigeria',
            $zone === self::ABROAD => $total ? 'Total to other countries' : 'Delivery to other countries',
            isset(Zones::points()[$zone]) => $total ? 'Total' : 'You collect it',
            default => ($total ? 'Total to ' : 'Delivery to ').Zones::name($zone),
        };
    }

    /**
     * The owner's other ways to deliver, besides the usual one, that have a price in all of these currencies. In one of
     * his own zones it is every way there, and the first is the usual one. For a buyer, ask offers().
     *
     * @param  list<string>  $currencies
     * @return array<string, array{id: string, zone: string, name: string, days: ?string, prices: array<string, int>, free_from?: array<string, int>}> by id
     */
    public static function methods(string $zone, array $currencies, ?int $grams = null): array
    {
        if (! self::isUsual($zone)) {
            return Zones::ways($zone, $currencies, $grams);
        }
        $methods = array_filter((array) Setting::get('shop.methods', []), fn (array $m) => $m['zone'] === $zone && $currencies !== [] && array_diff($currencies, array_keys($m['prices'])) === []);

        return self::keepsMore() ? array_column($methods, null, 'id') : [];
    }

    /**
     * Every currency in which these products, sent there, can really be charged.
     *
     * @param  iterable<Product>  $products
     * @return list<string>
     */
    public static function charged(string $zone, iterable $products, ?int $grams): array
    {
        return array_values(array_unique(array_filter(array_map(fn (string $code) => self::chargeCurrency($code, $products, $zone, $grams), self::currencies($products)))));
    }

    /**
     * The one rule for what a buyer sees, ticks and pays: the ways that have a price in every currency they can be charged
     * in there, so changing the currency never changes the way. Where the owner's zone has no such way there is nothing to
     * tick, and the first way in the charged currency counts.
     *
     * @param  iterable<Product>  $products
     * @return array<string, array{id: string, zone: string, name: string, days: ?string, prices: array<string, int>, free_from?: array<string, int>}> by id
     */
    public static function offers(string $zone, string $currency, iterable $products, ?int $grams): array
    {
        $ways = self::methods($zone, self::charged($zone, $products, $grams), $grams);

        return $ways !== [] || self::isUsual($zone) ? $ways : array_slice(self::methods($zone, [$currency], $grams), 0, 1, true);
    }

    /**
     * What the usual way costs, read in another currency than the charged one if the owner priced it there too.
     *
     * @param  iterable<Product>  $products
     */
    public static function usualFee(string $zone, string $charged, string $read, iterable $products, ?int $grams): ?int
    {
        return self::isUsual($zone) ? self::deliveryFee($zone, $read) : (array_values(self::offers($zone, $charged, $products, $grams))[0]['prices'][$read] ?? null);
    }

    /** How long the usual delivery takes, in the owner's words. */
    public static function standardDays(string $zone): ?string
    {
        return Setting::get('shop.standard', [])[$zone] ?? null;
    }

    /** From this price of the products on, before any discount, the usual delivery is free. */
    public static function freeFrom(string $zone, string $currency): ?int
    {
        return Setting::get('shop.free_from', [])[$zone][$currency] ?? null;
    }

    public static function smallest(string $currency): ?int
    {
        return Setting::get('shop.minimum', [])[$currency] ?? null;
    }

    /** Null when the owner does not wrap gifts, or set no price in this currency. */
    public static function wrapPrice(string $currency): ?int
    {
        return ShopSwitch::Gifts->isOn() && self::keepsMore() ? Setting::get('shop.wrap', [])[$currency] ?? null : null;
    }

    /** @return array<string, int> tax rates the owner entered, by country, in hundredths of a percent */
    public static function taxes(): array
    {
        return self::keepsMore() ? (array) Setting::get('shop.tax', []) : [];
    }

    public static function customs(): ?string
    {
        return Setting::get('shop.customs');
    }

    /** Whether an order can hold more than products and one delivery price (milestone 09). */
    public static function keepsMore(): bool
    {
        return ShopDiscount::ready();
    }

    /** @return list<string> countries where the owner does not sell, whatever delivery costs there */
    public static function closed(): array
    {
        return array_values(array_filter((array) Setting::get(self::CLOSED, []), is_string(...)));
    }

    /** @return array<string, string> code => name, only where the shop delivers */
    public static function countries(): array
    {
        // Asked once for each zone and not for each country: every question reads the settings again.
        $zones = Zones::all();
        $closed = self::closed();
        $of = [];
        foreach ($zones as $key => $zone) {
            foreach ($zone['states'] === [] ? $zone['countries'] : ['states'] as $place) {
                $of[$place][] = $key;
            }
        }
        $open = array_filter(array_combine($all = [self::HOME, self::ABROAD, ...array_keys($zones)], array_map(self::delivers(...), $all)));

        return array_filter(self::allCountries(), fn (string $code) => array_intersect(array_merge($of[$code] ?? [$code === 'NG' ? self::HOME : self::ABROAD], $code === 'NG' ? $of['states'] ?? [] : []), array_keys($open)) !== [] && ! in_array($code, $closed, true), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, string> code => name, Nigeria first */
    public static function allCountries(): array
    {
        $names = [];
        foreach (\ResourceBundle::create('en', 'ICUDATA-region')?->get('Countries') ?? [] as $code => $name) {
            if (is_string($name) && preg_match('/^[A-Z]{2}$/', (string) $code) === 1 && ! in_array($code, self::NOT_COUNTRIES, true)) {
                $names[$code] = $name;
            }
        }
        asort($names);

        return isset($names['NG']) ? ['NG' => $names['NG']] + $names : $names;
    }

    public static function currencyName(string $currency): string
    {
        return $currency === 'NGN' ? 'naira' : 'US dollars';
    }

    /** The owner's own words about delivery times and returns, shown before paying. */
    public static function terms(): ?string
    {
        return Setting::get('shop.terms');
    }
}
