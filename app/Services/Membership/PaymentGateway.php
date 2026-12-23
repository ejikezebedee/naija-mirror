<?php

namespace App\Services\Membership;

use App\Models\Membership;
use App\Models\MembershipOrder;

/**
 * What a payment company must offer for memberships and gifts. Rules every implementation keeps: the amount comes from
 * the stored order, never from the browser; an order counts as paid only after this server had it from the company itself
 * (amount, currency and order checked), through MembershipService::markPaid; card details never
 * touch this site.
 */
interface PaymentGateway
{
    /** Short machine name, stored with each order. */
    public function key(): string;

    /** True only when it is allowed to work here (its keys are present and the owner switched it on). */
    public function isActive(): bool;

    /** @return list<string> currencies it can charge */
    public function currencies(): array;

    /** The page where this order is paid. The site links to it (its forms may post only to this site). */
    public function payUrl(MembershipOrder $order): string;

    /** Stop future charges. Throws when the company did not confirm, so the member is never told so wrongly. */
    public function stopRenewal(Membership $membership): void;
}
