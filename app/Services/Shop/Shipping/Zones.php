<?php

namespace App\Services\Shop\Shipping;

use App\Models\Setting;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;

/**
 * Places with their own delivery prices, and places where buyers collect. The owner types every price; a place he did not
 * put in a zone keeps the usual price of the Shop page. Kept as settings, so every change has its old value.
 *
 * @phpstan-type Step array{up_to: int|null, prices: array<string, int>}
 * @phpstan-type Method array{id: string, name: string, days: string|null, free_from: array<string, int>, steps: list<Step>}
 * @phpstan-type Zone array{id: string, name: string, countries: list<string>, states: list<string>, blocked: bool, methods: list<Method>}
 * @phpstan-type Way array{id: string, zone: string, name: string, days: string|null, prices: array<string, int>, free_from: array<string, int>}
 * @phpstan-type Point array{id: string, name: string, country: string, address: string, hours: string|null, prices: array<string, int>}
 */
final class Zones
{
    /** Before a zone's own number in a form or a cart; the usual two are Shop::HOME and Shop::ABROAD. */
    public const ZONE = 'z';

    public const POINT = 'p';

    /** @return array<string, Zone> by "z" and its number: only those that change something */
    public static function all(): array
    {
        if (! ShopSwitch::Zones->isOn() || ! Shop::keepsMore()) {
            return [];
        }
        $zones = [];
        foreach ((array) Setting::get('shop.zones', []) as $zone) {
            if ($zone['blocked'] || $zone['methods'] !== []) {
                $zones[self::ZONE.$zone['id']] = $zone;
            }
        }

        return $zones;
    }

    /** The zone of an address, or null when the usual prices count. A state comes before its country. */
    public static function at(string $country, ?string $region = null): ?string
    {
        $state = $country === 'NG' ? States::code($region) : null;
        $found = null;
        foreach (self::all() as $key => $zone) {
            if ($state !== null && in_array($state, $zone['states'], true)) {
                return $key;
            }
            if (in_array($country, $zone['countries'], true)) {
                $found = $key;
            }
        }

        return $found;
    }

    /** Whether the state of a Nigerian address must be known. */
    public static function hasStates(): bool
    {
        return collect(self::all())->contains(fn (array $zone) => $zone['states'] !== []);
    }

    /** Whether any price depends on the weight. */
    public static function weigh(): bool
    {
        return Tables::ready('shipment_events') && collect(self::all())->contains(fn (array $zone) => collect($zone['methods'])->contains(fn (array $m) => collect($m['steps'])->contains(fn (array $s) => $s['up_to'] !== null)));
    }

    public static function isAbroad(string $key): bool
    {
        $zone = self::all()[$key] ?? null;

        return $zone !== null && $zone['states'] === [] && $zone['countries'] !== ['NG'];
    }

    /**
     * The ways to deliver in a zone, or the one of a collecting point, that have a price in all of these currencies for
     * this weight. The first one is the usual one there.
     *
     * @param  list<string>  $currencies
     * @param  int|null  $grams  null when it is not known
     * @return array<string, Way>
     */
    public static function ways(string $key, array $currencies, ?int $grams): array
    {
        if ($currencies === []) {
            return [];
        }
        $ways = [];
        $point = self::points()[$key] ?? null;
        if ($point !== null) {
            $ways[$point['id']] = ['id' => $point['id'], 'zone' => $key, 'name' => 'Collect it: '.$point['name'], 'days' => null, 'prices' => $point['prices'], 'free_from' => []];
        }
        foreach ((self::all()[$key] ?? ['blocked' => true, 'methods' => []])['blocked'] ? [] : self::all()[$key]['methods'] as $method) {
            $step = self::step($method['steps'], $grams);
            if ($step !== null) {
                $ways[$method['id']] = ['id' => $method['id'], 'zone' => $key, 'name' => $method['name'], 'days' => $method['days'], 'prices' => $step['prices'], 'free_from' => $method['free_from']];
            }
        }

        return array_filter($ways, fn (array $way) => array_diff($currencies, array_keys($way['prices'])) === []);
    }

    /**
     * @param  list<Step>  $steps  the lightest first
     * @return Step|null
     */
    private static function step(array $steps, ?int $grams): ?array
    {
        foreach ($steps as $step) {
            // With an unknown weight only a price for every weight is true.
            if ($grams === null ? $step['up_to'] === null && count($steps) === 1 : $step['up_to'] === null || $step['up_to'] >= $grams) {
                return $step;
            }
        }

        return null;
    }

    /** @return array<string, Point> by "p" and its number: where a buyer can collect, with a price in some currency */
    public static function points(): array
    {
        if (! ShopSwitch::Pickups->isOn() || ! Tables::ready('shipment_events')) {
            return [];
        }
        $points = [];
        foreach ((array) Setting::get('shop.pickups', []) as $point) {
            if ($point['prices'] !== []) {
                $points[self::POINT.$point['id']] = $point;
            }
        }

        return $points;
    }

    /** What buyers read for it: "Delivery to Lagos". */
    public static function name(string $key): ?string
    {
        return self::all()[$key]['name'] ?? self::points()[$key]['name'] ?? null;
    }
}
