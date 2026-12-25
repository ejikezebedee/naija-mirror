<?php

namespace App\Services\Shop\Payments;

use App\Models\PaymentAttempt;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Services\Membership\PracticeGateway;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/** For trying the pages. No money moves, and it never works on the live site (PracticeGateway::isActive). */
final class PracticeShop implements PaymentCompany
{
    public function __construct(private readonly PracticeGateway $practice) {}

    public function key(): string
    {
        return $this->practice->key();
    }

    public function isActive(): bool
    {
        return $this->practice->isActive();
    }

    public function open(ShopOrder $order, string $reference): string
    {
        return URL::temporarySignedRoute('shop.practice', now()->addHours(2), ['order' => $order->uuid]);
    }

    public function look(PaymentAttempt $attempt): PaymentAnswer
    {
        // Paid by its own button (CartController::practicePay), never by asking.
        return new PaymentAnswer(false);
    }

    public function refund(ShopRefund $refund): RefundAnswer
    {
        return $this->isActive() ? new RefundAnswer(RefundAnswer::DONE, 'practice-'.$refund->id, $refund->amount_minor, $refund->currency)
            : throw new RuntimeException('Practice payments work only on a private copy of the site.');
    }

    public function refundNow(ShopRefund $refund): RefundAnswer
    {
        return $this->refund($refund);
    }

    public function isDisputed(PaymentAttempt $attempt): bool
    {
        return false;
    }
}
