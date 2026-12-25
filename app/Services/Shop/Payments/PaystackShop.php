<?php

namespace App\Services\Shop\Payments;

use App\Models\PaymentAttempt;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Services\Membership\PaystackGateway;
use App\Services\Membership\PaystackRefused;
use RuntimeException;

/**
 * The shop's side of the Paystack connection that membership uses too: the same key, checks and signature. Field names follow
 * Paystack's published samples (github.com/PaystackOSS/doc-code-snippets, 2026-12-25).
 */
final class PaystackShop implements PaymentCompany
{
    public function __construct(private readonly PaystackGateway $paystack) {}

    public function key(): string
    {
        return PaystackGateway::KEY;
    }

    public function isActive(): bool
    {
        return $this->paystack->isActive();
    }

    public function open(ShopOrder $order, string $reference): string
    {
        return $this->paystack->start(['email' => mb_strtolower($order->email), 'amount' => $order->amount_minor, 'currency' => $order->currency,
            'reference' => $reference, 'callback_url' => route('shop.paid', $order->uuid)]);
    }

    public function look(PaymentAttempt $attempt): PaymentAnswer
    {
        $said = $this->paystack->seen($attempt->reference);
        $payment = PaystackGateway::matches($said, $attempt->reference, $attempt->amount_minor, $attempt->currency);
        if ($payment === null) {
            return new PaymentAnswer(false, ($said['status'] ?? null) === 'failed');
        }
        // The keys keep practice and real money apart already; this holds even if a key was mixed up.
        if (isset($payment['domain']) && ($payment['domain'] === 'live') !== app()->environment('production')) {
            throw new RuntimeException('A practice payment does not pay a real order, nor a real one a practice order.');
        }

        return new PaymentAnswer(true, false, isset($payment['id']) ? (string) $payment['id'] : null, is_string($payment['channel'] ?? null) ? substr($payment['channel'], 0, 30) : null, is_numeric($payment['fees'] ?? null) ? (int) $payment['fees'] : null);
    }

    public function refund(ShopRefund $refund): RefundAnswer
    {
        try {
            // Our number is in the note too: then a list shows it even if Paystack does not keep the "reference".
            return $this->read($this->paystack->refund(['transaction' => $refund->attempt->reference, 'amount' => $refund->amount_minor, 'currency' => $refund->currency,
                'reference' => $refund->reference(), 'merchant_note' => 'Order '.$refund->order->number().', '.$refund->reference()]));
        } catch (PaystackRefused $no) {
            // 409 says that there is one already, so that is not a no.
            throw $no->isClear() && $no->http !== 409 ? new RefundRefused($no->getMessage(), 0, $no) : $no;
        }
    }

    public function refundNow(ShopRefund $refund): ?RefundAnswer
    {
        if ($refund->provider_id !== null) {
            return $this->read($this->paystack->refundById($refund->provider_id));
        }
        $payment = $refund->attempt->provider_id ?? $this->paystack->seen($refund->attempt->reference)['id'] ?? null;
        $list = $payment === null ? [] : $this->paystack->refunds(['transaction' => (string) $payment]);
        $found = $this->ours($refund, $list) ?? $this->ours($refund, $this->paystack->refunds(['reference' => $refund->reference()]));
        if ($found !== null) {
            return $this->read($found);
        }
        if (! $this->provesMissing($refund, (string) $payment, $list)) {
            throw new RefundUnclear('Paystack did not say whether it has a refund of order '.$refund->order->number().'.');
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $list
     * @return array<array-key, mixed>|null
     */
    private function ours(ShopRefund $refund, array $list): ?array
    {
        foreach ($list as $one) {
            if (is_array($one) && (($one['reference'] ?? null) === $refund->reference() || (is_string($one['merchant_note'] ?? null) && str_contains($one['merchant_note'], $refund->reference())))) {
                return $one;
            }
        }

        return null;
    }

    /**
     * Only a list that shows the other refunds of this very payment proves that one is missing. An empty one can also mean
     * that Paystack is late or did not understand the question. One of the same amount since then, which nobody here knows,
     * may be ours under another number.
     *
     * @param  array<array-key, mixed>  $list
     */
    private function provesMissing(ShopRefund $refund, string $payment, array $list): bool
    {
        if ($list === [] || count($list) >= PaystackGateway::REFUNDS) {
            return false;
        }
        $others = ShopRefund::query()->where('attempt_id', $refund->attempt_id)->whereKeyNot($refund->id)->whereNotNull('provider_id')->pluck('provider_id')->all();
        foreach ($list as $one) {
            $of = is_array($one) ? ($one['transaction'] ?? null) : null;
            if (! is_array($one) || (string) (is_array($of) ? ($of['id'] ?? '') : $of) !== $payment || ! isset($one['id'], $one['amount'], $one['currency'])) {
                return false;
            }
            if (in_array((string) $one['id'], $others, true) || (int) $one['amount'] !== $refund->amount_minor || $one['currency'] !== $refund->currency) {
                continue;
            }
            $made = strtotime((string) ($one['createdAt'] ?? $one['created_at'] ?? ''));
            // Ten minutes for clocks that differ.
            if ($made === false || $refund->sent_at === null || $made > $refund->sent_at->getTimestamp() - 600) {
                return false;
            }
        }

        return true;
    }

    public function isDisputed(PaymentAttempt $attempt): bool
    {
        return ! in_array($this->paystack->dispute((string) $attempt->provider_id)['status'] ?? null, ['resolved', 'archived'], true);
    }

    /** @param  array<array-key, mixed>  $refund */
    private function read(array $refund): RefundAnswer
    {
        if (! isset($refund['id'], $refund['status'], $refund['amount'], $refund['currency'])) {
            throw new RuntimeException('Paystack gave an answer about a refund that cannot be read.');
        }

        return new RefundAnswer(match ($refund['status']) {
            'processed' => RefundAnswer::DONE,
            'failed' => RefundAnswer::FAILED,
            'needs-attention' => RefundAnswer::ATTENTION,
            default => RefundAnswer::ON_ITS_WAY,
        }, (string) $refund['id'], (int) $refund['amount'], (string) $refund['currency']);
    }
}
