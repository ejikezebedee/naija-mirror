<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Services\Membership\PaymentGateway;

/**
 * What the shop's pages need to know: which currencies can be charged, and what delivery costs. The owner types every
 * price in every currency; the site never converts one into another.
 */
final class Shop
{
    public const HOME = 'home';

    public const ABROAD = 'abroad';

    private const NOT_COUNTRIES = ['AC', 'CP', 'CQ', 'DG', 'EA', 'EU', 'EZ', 'IC', 'QO', 'TA', 'UN', 'XA', 'XB', 'ZZ'];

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
     */
    public static function chargeCurrency(string $chosen, iterable $products, ?string $zone = null): ?string
    {
        $products = collect($products);
        if ($zone === null && $products->every(fn (Product $p) => $p->isFree())) {
            return $chosen;
        }
        // What goes abroad is paid in dollars; naira only while nothing else can be charged.
        foreach ($zone === self::ABROAD && $chosen === 'NGN' ? ['USD', 'NGN'] : [$chosen, 'USD', 'NGN'] as $currency) {
            if (in_array($currency, self::takes(), true) && $products->every(fn (Product $p) => $p->priceIn($currency) !== null)
                && ($zone === null || self::deliveryFee($zone, $currency) !== null)) {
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
    public static function deliveryFee(string $zone, string $currency): ?int
    {
        $fee = Setting::get('shop.delivery', [])[$zone][$currency] ?? null;

        return is_int($fee) ? $fee : null;
    }

    public static function delivers(?string $zone = null): bool
    {
        return collect($zone === null ? [self::HOME, self::ABROAD] : [$zone])
            ->contains(fn (string $z) => collect(self::takes())->contains(fn (string $c) => self::deliveryFee($z, $c) !== null));
    }

    public static function zone(string $country): string
    {
        return $country === 'NG' ? self::HOME : self::ABROAD;
    }

    /**
     * The owner's other ways to deliver, besides the usual one, that have a price in all of these currencies.
     *
     * @param  list<string>  $currencies
     * @return array<string, array{id: string, zone: string, name: string, days: ?string, prices: array<string, int>}> by id
     */
    public static function methods(string $zone, array $currencies): array
    {
        $methods = array_filter((array) Setting::get('shop.methods', []), fn (array $m) => $m['zone'] === $zone && $currencies !== [] && array_diff($currencies, array_keys($m['prices'])) === []);

        return self::keepsMore() ? array_column($methods, null, 'id') : [];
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

    /** @return array<string, string> code => name, only where the shop delivers */
    public static function countries(): array
    {
        return array_filter(self::allCountries(), fn (string $code) => self::delivers(self::zone($code)), ARRAY_FILTER_USE_KEY);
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
