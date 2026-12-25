<?php

namespace App\Services\Shop\Payments;

use App\Models\PaymentAttempt;
use App\Models\ShopOrder;
use App\Models\ShopRefund;

/**
 * What the shop needs from a payment company. Every rule about orders, tries and refunds is on our side of this line; a new
 * company only has to answer these questions. The amount always comes from our record, never from a browser or a notice.
 */
interface PaymentCompany
{
    /** Short machine name, kept with the order. */
    public function key(): string;

    /** Whether its account is connected on this copy of the site. */
    public function isActive(): bool;

    /** The address of its own payment page. Card details are only ever typed there. */
    public function open(ShopOrder $order, string $reference): string;

    /**
     * How a payment stands now.
     *
     * @throws \App\Services\Membership\PaymentMismatch when another amount or currency was paid
     * @throws \Throwable when no answer came: then nothing is known
     */
    public function look(PaymentAttempt $attempt): PaymentAnswer;

    /**
     * Sends money back. Called once for each refund, never again: Refunds only asks after that.
     *
     * @throws RefundRefused when it certainly did not and will not happen
     * @throws \Throwable when no answer came: it may have happened
     */
    public function refund(ShopRefund $refund): RefundAnswer;

    /**
     * How a refund stands now. Null only when the answer proves that the company does not have it.
     *
     * @throws RefundUnclear when it answered and that does not settle it: the money may have gone
     * @throws \Throwable when no answer came
     */
    public function refundNow(ShopRefund $refund): ?RefundAnswer;

    /** Whether the buyer's complaint at their bank is still open. */
    public function isDisputed(PaymentAttempt $attempt): bool;
}
