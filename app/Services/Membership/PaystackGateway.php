<?php

namespace App\Services\Membership;

use App\Enums\MembershipPlan;
use App\Models\Membership;
use App\Models\MembershipOrder;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Memberships and gifts paid through Paystack. The card is entered on Paystack's page, never here. A payment counts only
 * after this server asked Paystack about it (transaction/verify); a notification only says when to ask.
 *
 * A membership is a Paystack subscription to a plan made here for each price; gifts are single payments. Field names
 * follow Paystack's own API description and samples (github.com/PaystackOSS/openapi and doc-code-snippets, 2026-12-17).
 */
final class PaystackGateway implements PaymentGateway
{
    public const KEY = 'paystack';

    /** So many refunds of one payment are read; a list that is full may leave some out. */
    public const REFUNDS = 50;

    /** So many payments are on one page of the list. */
    private const PAGE = 50;

    private const API = 'https://api.paystack.co';

    private const REFERENCE = 'nm-';

    /** Seconds a dated signature stays good. */
    private const TOLERANCE = 300;

    /** Every plan ever made here: renewals at an old price must still be recognised. */
    private const PLANS = 'membership.paystack_plans';

    /** @var array<string, mixed> the state in Paystack's last answer, by reference */
    private array $answers = [];

    public function __construct(private readonly MembershipService $service) {}

    public function key(): string
    {
        return self::KEY;
    }

    /** The live site takes only a live key and every other copy only a test key, so neither can do the other's work. */
    public function isActive(): bool
    {
        return str_starts_with($this->secret(), app()->environment('production') ? 'sk_live_' : 'sk_test_');
    }

    /** Of ours. Paystack has no euro; dollars must be switched on in the Paystack account (Members::chargesDollars). */
    public function currencies(): array
    {
        return ['NGN', 'USD'];
    }

    public function payUrl(MembershipOrder $order): string
    {
        return route('membership.pay', $order->uuid);
    }

    /** Paystack's page for this order. One order has one transaction, so opening it twice can never charge twice. */
    public function checkout(MembershipOrder $order): string
    {
        return Cache::lock('paystack:checkout:'.$order->id, 60)->block(20, function () use ($order): string {
            $order->refresh();
            if ($order->checkout_url !== null) {
                return $order->checkout_url;
            }
            $data = [
                'email' => mb_strtolower($order->email), 'amount' => $order->amount_minor, 'currency' => $order->currency,
                'reference' => self::REFERENCE.$order->uuid, 'callback_url' => route('membership.paid', $order->uuid),
            ];
            if (! $order->isGift()) {
                // Only a card can be charged again.
                $data += ['plan' => $this->planCode($order->plan, $order->amount_minor, $order->currency), 'channels' => ['card']];
            }
            $url = $this->start($data);
            $order->update(['checkout_url' => $url]);

            return $url;
        });
    }

    /**
     * Opens one payment at Paystack and returns the address of its page. The shop uses it too (ShopCheckout).
     *
     * @param  array<string, mixed>  $data
     */
    public function start(array $data): string
    {
        $url = (string) ($this->call('post', '/transaction/initialize', $data)['authorization_url'] ?? '');
        if (preg_match('#^https://([a-z0-9-]+\.)*paystack\.com/#', $url) !== 1) {
            throw new RuntimeException('Paystack returned no checkout address.');
        }

        return $url;
    }

    /**
     * The payment, when Paystack says it succeeded with our amount and currency; null when it is not paid.
     *
     * @return array<string, mixed>|null
     */
    public function verified(string $reference, int $amount, string $currency): ?array
    {
        return self::matches($this->seen($reference), $reference, $amount, $currency);
    }

    /** What Paystack says about a payment now, whether it succeeded or not. @return array<string, mixed> */
    public function seen(string $reference): array
    {
        $payment = $this->call('get', '/transaction/verify/'.rawurlencode($reference));
        $this->answers = [$reference => $payment['status'] ?? null];

        return $payment;
    }

    /**
     * The one check that decides whether an answer of seen() is our money.
     *
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>|null
     */
    public static function matches(array $payment, string $reference, int $amount, string $currency): ?array
    {
        if (! self::succeeded($payment, $reference)) {
            return null;
        }
        // "requested_amount" is ours; "amount" is larger when the account makes the payer carry Paystack's fee.
        $asked = (int) ($payment['requested_amount'] ?? $payment['amount']);
        if ($asked !== $amount || (int) $payment['amount'] < $amount || $payment['currency'] !== $currency) {
            throw new PaymentMismatch('A Paystack payment does not match its order '.self::named($reference).'.');
        }

        return $payment;
    }

    /** Whether Paystack's last answer about this payment was that it cannot succeed. "Abandoned" is not that: the page may still be open. */
    public function cannotSucceed(string $reference): bool
    {
        return in_array($this->answers[$reference] ?? null, ['failed', 'reversed'], true);
    }

    /** Asks Paystack whether this order was paid, and records it. Safe to call any number of times. */
    public function confirm(MembershipOrder $order): bool
    {
        $reference = self::REFERENCE.$order->uuid;
        $payment = $this->verified($reference, $order->amount_minor, $order->currency);
        if ($payment === null) {
            return false;
        }
        $this->service->markPaid($order, $reference);
        if (! $order->isGift() && filled($payment['customer']['customer_code'] ?? null)) {
            Membership::query()->where('email_hash', $order->email_hash)->update(['provider' => self::KEY,
                'provider_customer' => $payment['customer']['customer_code'], 'provider_customer_id' => $payment['customer']['id'] ?? null]);
        }

        return true;
    }

    /** A successful charge: the first payment of one of our orders, or a renewal. Anything else on the account is ignored. */
    public function charged(string $reference, ?string $planCode): void
    {
        $uuid = Str::after($reference, self::REFERENCE);
        if (str_starts_with($reference, self::REFERENCE) && Str::isUuid($uuid)) {
            $order = MembershipOrder::query()->where('provider', self::KEY)->where('uuid', $uuid)->first();
            if ($order !== null) {
                $this->confirm($order);
            }

            return;
        }
        $plan = $this->planFor($planCode);
        if ($plan === null) {
            return;
        }
        // Not confirmed yet: tried again later, never dropped.
        $payment = $this->payment($reference) ?? throw new RuntimeException('A Paystack renewal is not confirmed yet.');
        $member = Membership::query()->where('provider', self::KEY)->where('provider_customer', (string) ($payment['customer']['customer_code'] ?? ''))->first();
        if ($member === null) {
            // Money without a member must be seen: the job is tried again, then kept with the failed jobs.
            throw new RuntimeException('A Paystack renewal has no member.');
        }
        $this->service->renew($member, $plan, (int) $payment['amount'], (string) $payment['currency'], self::KEY, $reference);
        $this->syncRenewal($member);
    }

    /**
     * Brings a member in line with their subscriptions at Paystack: none may charge after the member said stop; otherwise
     * only the newest one does (someone who moved from monthly to yearly must not pay both), and "renews" says whether one
     * still does.
     */
    public function syncRenewal(Membership $member): void
    {
        MembershipService::exclusively($member, function () use ($member): void {
            if ($member->refresh()->renewal_stopped_at !== null) {
                // They may have joined again a moment ago: that payment withdraws the stop, so record it first.
                MembershipOrder::query()->where('email_hash', $member->email_hash)->where('kind', MembershipOrder::JOIN)->where('provider', self::KEY)
                    ->where('status', MembershipOrder::PENDING)->whereNotNull('checkout_url')->where('created_at', '>', now()->subDays(3))->get()
                    ->each(fn (MembershipOrder $order) => $this->confirm($order));
                $member->refresh();
            }
            $subscriptions = $this->subscriptions($member);
            if ($subscriptions === []) {
                return; // Not known there yet: that says nothing about renewing.
            }
            $charging = collect($subscriptions)->filter(fn (array $s) => self::charges($s))->sortByDesc(fn (array $s) => (string) ($s['createdAt'] ?? ''))->values();
            $keep = $member->renewal_stopped_at === null ? 1 : 0;
            $charging->slice($keep)->each(fn (array $s) => $this->disable($s));
            $member->update(['renews' => $keep === 1 && $charging->isNotEmpty()]);
        });
    }

    /** Renewals whose notification never arrived. */
    public function collectRenewals(Membership $member): void
    {
        $payments = $this->paidSince(now()->subDays(10), ['customer_code' => $member->provider_customer]);
        $payments = array_filter($payments, fn ($p) => is_array($p) && is_string($p['reference'] ?? null) && ($p['customer']['customer_code'] ?? null) === $member->provider_customer);
        $known = MembershipOrder::query()->where('provider', self::KEY)->whereIn('provider_reference', array_column($payments, 'reference'))->pluck('provider_reference')->all();
        foreach ($payments as $payment) {
            if (! in_array($payment['reference'], $known, true)) {
                // The list may leave the plan out; the payment itself is then asked.
                $this->charged($payment['reference'], self::code($payment) ?? self::code($this->payment($payment['reference']) ?? []));
            }
        }
    }

    /**
     * Every payment that reached us since a day, of the shop and of members, without anything about the buyer.
     *
     * @return list<array{reference: string, amount: int, currency: string, day: string|null}>
     *
     * @throws RuntimeException when the list could not be read to its end
     */
    public function received(CarbonInterface $since): array
    {
        $found = [];
        for ($page = 1; ; $page++) {
            $payments = $this->paidSince($since, ['page' => $page]);
            $known = count($found);
            foreach ($payments as $payment) {
                $reference = is_array($payment) ? ($payment['reference'] ?? null) : null;
                if (is_string($reference)) {
                    $found[$reference] = $payment;
                }
            }
            if (count($found) > $known) {
                continue;
            }
            // A whole page of payments that were all there before: it does not turn the page, so the rest is unknown.
            if (count($payments) >= self::PAGE) {
                throw new RuntimeException('Paystack gave the same page of its list again.');
            }
            break;
        }
        $list = [];
        foreach ($found as $reference => $payment) {
            $time = strtotime((string) ($payment['paid_at'] ?? $payment['paidAt'] ?? $payment['created_at'] ?? $payment['createdAt'] ?? ''));
            // Looked at here as well, in case the list holds more than was asked for. Without a day it stays in.
            if (self::succeeded($payment, $reference) && ($time === false || $time >= $since->getTimestamp())) {
                $list[] = ['reference' => $reference, 'amount' => (int) $payment['amount'], 'currency' => (string) $payment['currency'], 'day' => $time === false ? null : gmdate('Y-m-d', $time)];
            }
        }

        return $list;
    }

    /**
     * One page of the payments that succeeded.
     *
     * @param  array<string, mixed>  $about
     * @return array<array-key, mixed>
     */
    private function paidSince(CarbonInterface $since, array $about): array
    {
        return $this->call('get', '/transaction', $about + ['status' => 'success', 'from' => $since->toIso8601String(), 'per_page' => self::PAGE]);
    }

    /**
     * Stops what can charge now. A subscription that Paystack is still making appears a moment later: the stop is kept
     * with the member (renewal_stopped_at), and syncRenewal() disables it long before its first charge.
     */
    public function stopRenewal(Membership $membership): void
    {
        if (! $membership->hasCustomer() || $membership->provider_customer_id === null) {
            throw new RuntimeException('This member is not linked to Paystack yet.');
        }
        foreach (array_filter($this->subscriptions($membership), fn (array $s) => self::charges($s)) as $subscription) {
            $this->disable($subscription);
        }
    }

    /**
     * Whether Paystack sent this notification. It signs the exact bytes: today with the secret key (X-Paystack-Signature),
     * and in its newer, dated form with a separate webhook secret (Paystack-Signature). Either one is proof.
     */
    public function isGenuine(string $body, ?string $signature, ?string $dated): bool
    {
        if (is_string($signature) && $this->isActive() && hash_equals(hash_hmac('sha512', $body, $this->secret()), $signature)) {
            return true;
        }
        $secret = (string) config('membership.paystack.webhook_secret');
        if ($secret === '' || $dated === null || preg_match_all('/(?:^|,)\s*t=(\d{1,12})\s*(?=,|$)/', $dated, $times) !== 1
            || abs(now()->getTimestamp() - (int) $times[1][0]) > self::TOLERANCE) {
            return false;
        }
        $expected = hash_hmac('sha512', $times[1][0].'.'.$body, $secret);
        preg_match_all('/(?:^|,)\s*v1=[^:,]*:([0-9a-f]{128})\s*(?=,|$)/', $dated, $signatures);

        return collect($signatures[1])->contains(fn (string $given) => hash_equals($expected, $given));
    }

    /** @return array<string, mixed>|null the payment, when Paystack says it succeeded */
    private function payment(string $reference): ?array
    {
        $payment = $this->seen($reference);

        return self::succeeded($payment, $reference) ? $payment : null;
    }

    /** @param  array<string, mixed>  $payment */
    private static function succeeded(array $payment, string $reference): bool
    {
        return ($payment['status'] ?? null) === 'success' && ($payment['reference'] ?? null) === $reference && isset($payment['amount'], $payment['currency']);
    }

    /**
     * Gives money back. Paystack's published samples say that it takes one "reference" only once; that is not proven with an
     * account, so nothing here may count on it: a refund is sent once and then only asked about.
     *
     * @param  array{transaction: string, amount: int, currency: string, reference: string, merchant_note: string}  $data
     * @return array<string, mixed>
     */
    public function refund(array $data): array
    {
        return $this->call('post', '/refund', $data);
    }

    /** @return array<string, mixed> */
    public function refundById(string $id): array
    {
        return $this->call('get', '/refund/'.rawurlencode($id));
    }

    /**
     * @param  array<string, string>  $about  "transaction" (Paystack's number of the payment) or "reference" (ours of the refund)
     * @return array<array-key, mixed> at most REFUNDS of them; whether Paystack listens to $about is not proven
     */
    public function refunds(array $about): array
    {
        return $this->call('get', '/refund', $about + ['perPage' => (string) self::REFUNDS]);
    }

    /** What Paystack says about the buyer's complaint at their bank. @return array<string, mixed> */
    public function dispute(string $transactionId): array
    {
        return $this->call('get', '/dispute/transaction/'.rawurlencode($transactionId));
    }

    /** @return list<array<string, mixed>> this member's subscriptions to our plans */
    private function subscriptions(Membership $member): array
    {
        if ($member->provider_customer === null || $member->provider_customer_id === null) {
            return [];
        }
        $all = $this->call('get', '/subscription', ['customer' => $member->provider_customer_id, 'perPage' => 100]);

        // Checked here as well: another customer's subscription must never be touched.
        return array_values(array_filter($all, fn ($s) => is_array($s) && ($s['customer']['customer_code'] ?? null) === $member->provider_customer && $this->planFor(self::code($s)) !== null));
    }

    /** @param  array<string, mixed>  $subscription */
    private static function charges(array $subscription): bool
    {
        return in_array($subscription['status'] ?? null, ['active', 'attention'], true);
    }

    /** @param  array<string, mixed>  $subscription */
    private function disable(array $subscription): void
    {
        $this->call('post', '/subscription/disable', ['code' => $subscription['subscription_code'], 'token' => $subscription['email_token']]);
    }

    /** @param  array<string, mixed>  $item */
    private static function code(array $item): ?string
    {
        $plan = ($item['plan'] ?? null) ?: ($item['plan_object'] ?? null);
        $code = is_array($plan) ? ($plan['plan_code'] ?? null) : $plan;

        return is_string($code) && $code !== '' ? $code : null;
    }

    private function planFor(?string $code): ?MembershipPlan
    {
        $name = $code === null ? false : array_search($code, (array) Setting::uncached(self::PLANS, []), true);

        return $name === false ? null : MembershipPlan::tryFrom(explode('|', (string) $name)[1] ?? '');
    }

    private function planCode(MembershipPlan $plan, int $amount, string $currency): string
    {
        // The account is part of the name: a plan of the test account does not exist in the live one.
        $name = implode('|', [substr(hash('sha256', $this->secret()), 0, 12), $plan->value, $currency, $amount]);

        return Cache::lock('paystack:plans', 60)->block(20, function () use ($name, $plan, $amount, $currency): string {
            $plans = (array) Setting::uncached(self::PLANS, []);
            if (! isset($plans[$name])) {
                $code = (string) ($this->call('post', '/plan', ['name' => config('app.name').' membership, '.mb_strtolower($plan->label()),
                    'amount' => $amount, 'currency' => $currency, 'interval' => $plan === MembershipPlan::Month ? 'monthly' : 'annually', 'send_sms' => false])['plan_code'] ?? '');
                if ($code === '') {
                    throw new RuntimeException('Paystack returned no plan.');
                }
                $plans[$name] = $code;
                Setting::put(self::PLANS, $plans);
            }

            return $plans[$name];
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function call(string $method, string $path, array $data = []): array
    {
        if (! $this->isActive()) {
            throw new RuntimeException('Paystack is not connected.');
        }
        try {
            $response = Http::withToken($this->secret())->acceptJson()->connectTimeout(5)->timeout(15)->{$method}(self::API.$path, $data);
        } catch (ConnectionException $e) {
            // Without the first one: its text holds the whole address.
            throw new ConnectionException(self::named($e->getMessage()));
        }
        if (! $response->successful() || $response->json('status') !== true) {
            // Never the request or the answer: they can hold a reader's address.
            throw new PaystackRefused('Paystack refused '.self::named((string) strtok($path, '?')).' (HTTP '.$response->status().').', $response->status());
        }

        return (array) $response->json('data', []);
    }

    /** For the log: a shop payment's reference holds the secret address of the buyer's page, so only the order number stays. */
    public static function named(string $text): string
    {
        return (string) preg_replace_callback('/nms-([0-9a-f]{8})-[0-9a-f-]{27}(?:-(\d{1,3})(?!\d))?/i', fn (array $m): string => 'order '.strtoupper($m[1]).(isset($m[2]) ? ' try '.$m[2] : ''), $text);
    }

    private function secret(): string
    {
        return (string) config('membership.paystack.secret_key');
    }
}
