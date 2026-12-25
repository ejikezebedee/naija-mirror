<?php

namespace App\Services\Shop\Payments;

/** What a payment company says about one payment. */
final readonly class PaymentAnswer
{
    /**
     * @param  bool  $paid  only when the amount and the currency are ours too
     * @param  bool  $declined  it failed, so the buyer may get a new payment
     */
    public function __construct(public bool $paid, public bool $declined = false, public ?string $id = null, public ?string $channel = null, public ?int $fee = null) {}
}
