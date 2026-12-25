<?php

namespace App\Services\Shop;

use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ShopDiscount;
use App\Support\Money;
use App\Support\Shop;
use App\Support\ShopSwitch;
use Illuminate\Support\Collection;

/**
 * The one place that works out what a cart costs, from the owner's own numbers. Nothing a browser sends is an amount.
 *
 * One discount counts for an order: the one that saves the buyer most, their code or one that counts by itself.
 *
 * @phpstan-type Lines Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}>
 * @phpstan-type Choices array{method?: array<string, string>, wrap?: bool, code?: ?string}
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
     */
    public function of(Collection $lines, string $currency, ?string $zone, array $choices = [], ?string $buyer = null, array $except = []): Quote
    {
        $items = $this->sum($lines, $currency);
        $method = $zone === null ? null : (Shop::methods($zone, [$currency])[$choices['method'][$zone] ?? ''] ?? null);
        $delivery = $method['prices'][$currency] ?? ($zone === null ? 0 : (int) Shop::deliveryFee($zone, $currency));
        $freeFrom = $zone !== null && $method === null && $delivery > 0 ? Shop::freeFrom($zone, $currency) : null;
        if ($freeFrom !== null && $items >= $freeFrom) {
            [$delivery, $freeFrom] = [0, null];
        }
        [$best, $saves, $problem] = [null, 0, null];
        if (ShopDiscount::ready() && ShopSwitch::Discounts->isOn()) {
            foreach ($this->automatic ??= ShopDiscount::query()->whereNull('code')->where('active', true)->orderBy('id')->get() as $discount) {
                $try = $this->saves($discount, $lines, $items, $currency, $zone, $method === null ? $delivery : 0, $buyer, $except);
                if (is_int($try) && $try > $saves) {
                    [$best, $saves] = [$discount, $try];
                }
            }
            $code = ShopDiscount::plain($choices['code'] ?? null);
            if ($code !== null) {
                $discount = $this->byCode($code);
                $try = $discount === null ? 'The code '.$code.' is not valid.'
                    : ($discount->kind === 'delivery' && $method !== null ? 'The code '.$code.' makes the usual delivery free. Choose the usual delivery to use it.'
                        : $this->saves($discount, $lines, $items, $currency, $zone, $delivery, $buyer, $except));
                if (is_string($try)) {
                    $problem = $try;
                } elseif ($try > $saves) {
                    [$best, $saves] = [$discount, $try];
                }
            }
        }
        $isDelivery = $best?->kind === 'delivery';
        $smallest = Shop::smallest($currency);

        return new Quote($currency, $items, $best, $isDelivery ? 0 : $saves, $isDelivery ? 0 : $delivery, $method['name'] ?? null,
            $zone === null ? null : ($method['days'] ?? Shop::standardDays($zone)), $zone !== null && ($choices['wrap'] ?? false) ? Shop::wrapPrice($currency) : null,
            $problem, $smallest !== null && $items > 0 && $items < $smallest ? $smallest : null, $freeFrom);
    }

    /** The tax inside an amount, for a rate in hundredths of a percent. */
    public static function taxIn(int $amount, int $rate): int
    {
        return (int) round($amount * $rate / (10000 + $rate));
    }

    public function byCode(string $code): ?ShopDiscount
    {
        return $this->codes[$code] ??= ShopDiscount::query()->where('code', $code)->first();
    }

    /**
     * @param  Lines  $lines
     * @param  list<int>  $except
     * @return int|string what it takes off, or why it does not count
     */
    private function saves(ShopDiscount $discount, Collection $lines, int $items, string $currency, ?string $zone, int $delivery, ?string $buyer, array $except): int|string
    {
        $code = 'The code '.$discount->label();
        if (! $discount->runs()) {
            return $code.' is not valid.';
        }
        $for = $discount->products === null ? $items : $this->sum($lines->filter(fn (array $line) => in_array($line['product']->id, $discount->products, true)), $currency);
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
        if ($discount->isUsedUp($buyer, $except)) {
            return $code.' cannot be used any more, or not with this email address.';
        }

        return match ($discount->kind) {
            'percent' => intdiv($for * min(100, (int) $discount->percent), 100),
            'amount' => min($for, $discount->amounts[$currency]),
            'delivery' => $delivery,
        };
    }

    /** @param  Lines  $lines */
    private function sum(Collection $lines, string $currency): int
    {
        return (int) $lines->sum(fn (array $line) => (int) $line['product']->priceIn($currency) * $line['quantity']);
    }
}
