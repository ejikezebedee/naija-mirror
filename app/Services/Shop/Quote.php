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
     */
    public function __construct(
        public string $currency, public int $items, public ?ShopDiscount $discount, public int $off, public int $delivery,
        public ?string $method, public ?string $days, public ?int $wrap, public ?string $problem, public ?int $smallest, public ?int $freeFrom,
    ) {}

    public function total(): int
    {
        return $this->items - $this->off + $this->delivery + (int) $this->wrap;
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
