<?php

namespace App\Services\Membership;

use App\Models\Membership;
use App\Models\MembershipOrder;
use Illuminate\Support\Facades\URL;

/** A pretend checkout for trying the pages. No money moves. It can never work on the live site: local and testing only. */
final class PracticeGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'practice';
    }

    public function isActive(): bool
    {
        return app()->environment('local', 'testing');
    }

    /** The same as Paystack's, so a private copy shows what buyers will really see. */
    public function currencies(): array
    {
        return ['NGN', 'USD'];
    }

    public function payUrl(MembershipOrder $order): string
    {
        return URL::temporarySignedRoute('membership.practice', now()->addHours(2), ['order' => $order->uuid]);
    }

    public function stopRenewal(Membership $membership): void {}
}
