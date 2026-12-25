<?php

namespace App\Services\Shop;

use App\Models\ShopDiscount;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/** What a cart costs in one currency, worked out by Totals. The cart shows it, and the order is made from it. */
final readonly class Quote
{
    /**
     * @param  int|null  $wrap  null when it is not wrapped, 0 when that is free
     * @param  string|null  $problem  why the buyer's code takes nothing off, in words for the buyer
     * @param  int|null  $smallest  the owner's smallest order, when this cart is below it
     * @param  int|null  $freeFrom  from this amount on the usual delivery is free, when this cart is below it
     * @param  list<array{0: ShopDiscount, 1: int}>  $counted  every discount that counts, with what it takes off
     * @param  string|null  $hint  a discount for a first order that counts once we know who buys
     * @param  int  $points  the buyer's points that pay a part, worth $pointsOff
     */
    public function __construct(
        public string $currency, public int $items, public ?ShopDiscount $discount, public int $off, public int $delivery,
        public ?string $method, public ?string $days, public ?int $wrap, public ?string $problem, public ?int $smallest, public ?int $freeFrom,
        public array $counted = [], public ?string $hint = null, public int $points = 0, public int $pointsOff = 0,
    ) {}

    public function total(): int
    {
        return $this->items - $this->off - $this->pointsOff + $this->delivery + (int) $this->wrap;
    }

    /** The names of what takes something off the products. */
    public function offLabel(): string
    {
        return collect($this->counted)->filter(fn (array $one) => $one[0]->kind !== 'delivery')->map(fn (array $one) => $one[0]->label())->join(' + ');
    }

    /** Why the usual delivery is free, when a discount makes it so. */
    public function deliveryLabel(): ?string
    {
        $free = collect($this->counted)->first(fn (array $one) => $one[0]->kind === 'delivery');

        return $free === null ? null : $free[0]->label();
    }

    /** @return list<int> */
    public function discountIds(): array
    {
        return array_map(fn (array $one) => $one[0]->id, $this->counted);
    }

    public function has(string $rule): bool
    {
        return collect($this->counted)->contains(fn (array $one) => (bool) $one[0]->$rule);
    }

    /** No order is made with a code that does not count, or below the smallest amount. */
    public function check(): void
    {
        if ($this->problem !== null) {
            throw ValidationException::withMessages(['code' => $this->problem]);
        }
        if ($this->smallest !== null) {
            throw ValidationException::withMessages(['cart' => 'The smallest order is '.Money::label($this->smallest, $this->currency).', without delivery.']);
        }
    }
}
