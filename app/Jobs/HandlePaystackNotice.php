<?php

namespace App\Jobs;

use App\Models\Membership;
use App\Services\Membership\PaystackGateway;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\ShopCheckout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Acts on one signed Paystack notification, after Paystack got its quick answer. Carries codes only, no address or card. */
class HandlePaystackNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 6;

    public int $timeout = 55;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 1800, 7200];

    public function __construct(public readonly string $event, public readonly ?string $reference, public readonly ?string $customer, public readonly ?string $plan) {}

    public function handle(PaystackGateway $paystack): void
    {
        if ($this->event === 'charge.success') {
            if ($this->reference !== null && ShopCheckout::owns($this->reference)) {
                app(ShopCheckout::class)->charged($this->reference);
            } elseif ($this->reference !== null) {
                $paystack->charged($this->reference, $this->plan);
            }

            return;
        }
        if (str_starts_with($this->event, 'refund.') || str_starts_with($this->event, 'charge.dispute.')) {
            $payment = $this->reference !== null && ShopCheckout::owns($this->reference) && Attempts::ready() ? app(Attempts::class)->find(PaystackGateway::KEY, $this->reference) : null;
            if ($payment !== null) {
                str_starts_with($this->event, 'refund.') ? app(Refunds::class)->notice($payment, $this->event === 'refund.processed') : app(Attempts::class)->disputed($payment);
            }

            return;
        }
        $member = $this->customer === null ? null : Membership::query()->where('provider', PaystackGateway::KEY)->where('provider_customer', $this->customer)->first();
        if ($member !== null) {
            $paystack->syncRenewal($member);
        } elseif ($this->event === 'subscription.create' && $this->attempts() < 3 && $this->job?->getConnectionName() !== 'sync') {
            // It can arrive before the first payment is recorded.
            $this->release(60);
        }
    }
}
