<?php

namespace App\Http\Controllers\Public;

use App\Jobs\HandlePaystackNotice;
use App\Services\Membership\PaystackGateway;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Where Paystack reports payments and stopped renewals. No session or CSRF token: the signature is the proof. */
final class PaystackNoticeController
{
    private const EVENTS = ['charge.success', 'subscription.create', 'subscription.not_renew', 'subscription.disable'];

    /** About money of the shop that goes back, or that a bank questions. They name the payment in another place. */
    private const AFTER = ['refund.pending', 'refund.processing', 'refund.processed', 'refund.failed', 'refund.needs-attention', 'charge.dispute.create', 'charge.dispute.remind', 'charge.dispute.resolve'];

    public function __invoke(Request $request, PaystackGateway $paystack): Response
    {
        abort_unless($paystack->isActive(), 404);
        $body = $request->getContent();
        abort_unless($paystack->isGenuine($body, $request->header('X-Paystack-Signature'), $request->header('Paystack-Signature')), 401);
        $notice = json_decode($body, true);
        $event = is_array($notice) ? ($notice['event'] ?? null) : null;
        $text = fn (string $path): ?string => is_string($value = data_get($notice, 'data.'.$path)) && $value !== '' ? $value : null;
        if (in_array($event, self::EVENTS, true)) {
            HandlePaystackNotice::dispatch($event, $text('reference'), $text('customer.customer_code'), $text('plan.plan_code'));
        } elseif (in_array($event, self::AFTER, true)) {
            HandlePaystackNotice::dispatch($event, $text('transaction_reference') ?? $text('transaction.reference'), null, null);
        }

        return response()->noContent(200)->header('Cache-Control', 'no-store');
    }
}
