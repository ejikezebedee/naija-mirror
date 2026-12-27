<?php

namespace App\Services\Shop\Payments;

use App\Mail\ShopMoneyAlert;
use App\Models\MoneyAlert;
use App\Models\PaymentAttempt;
use App\Models\ShopOrder;
use App\Services\Membership\PaymentMismatch;
use App\Support\ShopOffice;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * Every try to pay an order. The buyer gets a new one only after the payment company says the last one failed, because each is
 * a payment of its own: two open ones could both be paid. If that happens all the same, the second is EXTRA and shown to staff.
 */
final class Attempts
{
    /** Tells the shop's payments from memberships ("nm-") on the same account. */
    public const REFERENCE = 'nms-';

    /** So many times the payment page can be opened for one order. */
    public const MOST = 15;

    public static function ready(): bool
    {
        return Tables::ready('shop_refunds');
    }

    /**
     * The payment page of an order. The caller holds the order's lock, so two presses never open two payments.
     *
     * @param  bool  $declined  the payment company said just now that every page the buyer saw has failed (declined())
     * @param  callable(string): void  $note
     */
    public function page(ShopOrder $order, bool $declined, callable $note): string
    {
        $company = Companies::of($order->provider) ?? throw new RuntimeException('This order has no payment company.');
        $last = $this->of($order)->last();
        $shown = $this->shown($order)->first();
        $many = $last !== null && $last->number >= self::MOST;
        // No answer means no: the old page still works, and it is the same payment.
        if ($shown?->page !== null && ($many || ! $declined || ! ShopSwitch::Retries->isOn())) {
            return $shown->page;
        }
        if ($many) {
            throw new RuntimeException('The payment page of this order did not open too many times.');
        }
        $number = ($last->number ?? 0) + 1;
        $try = $order->attempts()->create(['number' => $number, 'provider' => $order->provider, 'reference' => self::reference($order, $number), 'state' => PaymentAttempt::UNOPENED,
            'amount_minor' => $order->amount_minor, 'currency' => $order->currency]);
        try {
            $page = $company->open($order, $try->reference);
        } catch (Throwable $e) {
            $note('pay_failed');
            throw $e;
        }
        $try->update(['page' => $page, 'state' => PaymentAttempt::OPEN]);
        $order->update(['checkout_url' => $page]);
        $note($shown === null ? 'pay_opened' : 'pay_again');

        return $page;
    }

    /**
     * Those whose page the buyer can have open, newest first.
     *
     * @return Collection<int, PaymentAttempt>
     */
    public function shown(ShopOrder $order): Collection
    {
        return $this->of($order)->filter(fn (PaymentAttempt $try) => $try->page !== null)->reverse()->values();
    }

    /** Every page the buyer saw failed, by the last answers of the payment company. One that may still be open is not that. */
    public function haveFailed(ShopOrder $order): bool
    {
        $shown = $this->shown($order);

        return $shown->isNotEmpty() && $shown->every(fn (PaymentAttempt $try) => $try->state === PaymentAttempt::FAILED);
    }

    /** With new tries switched off, a declined payment ends its order, and the buyer orders again. */
    public function isOver(ShopOrder $order): bool
    {
        return self::ready() && ! ShopSwitch::Retries->isOn() && $order->attempts()->reorder('number', 'desc')->first()?->state === PaymentAttempt::FAILED;
    }

    /**
     * Asks the payment company about one try. Whether it pays the order is decided by the caller, under the order's lock.
     *
     * @throws Throwable when it was not our amount, or no answer came
     */
    public function ask(PaymentAttempt $try): bool
    {
        $company = Companies::of($try->provider) ?? throw new RuntimeException('This payment has no payment company.');
        try {
            $answer = $company->look($try);
        } catch (Throwable $e) {
            $problem = $e instanceof PaymentMismatch ? 'amount' : 'no_answer';
            // A wrong amount stays the thing to look at, also when a later question gets no answer.
            $new = $try->problem !== $problem && $try->problem !== 'amount';
            $this->unpaid($try, ['looked_at' => now()] + ($new ? ['problem' => $problem] : []));
            if ($new && $problem === 'amount') {
                $this->alert($try->order, 'Another amount or currency was paid than the order asks for.');
            }
            throw $e;
        }
        if (! $answer->paid) {
            $this->unpaid($try, ['looked_at' => now(), 'state' => $answer->declined ? PaymentAttempt::FAILED : ($try->state === PaymentAttempt::UNOPENED ? PaymentAttempt::UNOPENED : PaymentAttempt::OPEN)] + ($try->problem === 'no_answer' ? ['problem' => null] : []));

            return false;
        }
        $try->update(['looked_at' => now(), 'provider_id' => $answer->id, 'channel' => $answer->channel, 'fee_minor' => $answer->fee, 'problem' => null]);

        return true;
    }

    /** Never over a payment that somebody else recorded meanwhile. @param  array<string, mixed>  $values */
    private function unpaid(PaymentAttempt $try, array $values): void
    {
        PaymentAttempt::query()->whereKey($try->id)->whereNotIn('state', [PaymentAttempt::PAID, PaymentAttempt::EXTRA])->update($values);
        $try->refresh();
    }

    /** The money of this reference pays the order. Called under the order's lock. */
    public function paid(ShopOrder $order, string $reference): void
    {
        $this->row($order, $reference)->update(['state' => PaymentAttempt::PAID, 'paid_at' => now()]);
    }

    /** Money came for an order that is paid already. True the first time. Called under the order's lock. */
    public function extra(ShopOrder $order, string $reference): bool
    {
        if (Companies::of($order->provider) === null) {
            return false;
        }
        if ($order->provider_reference === $reference) {
            $this->heal($order);

            return false;
        }
        $try = $this->row($order, $reference);
        if ($try->hasMoney()) {
            return false;
        }
        $try->update(['state' => PaymentAttempt::EXTRA, 'paid_at' => now()]);

        return true;
    }

    /**
     * All tries of an order, oldest first. An order from before this part of the shop gets its one try written down now.
     *
     * @return Collection<int, PaymentAttempt>
     */
    public function of(ShopOrder $order): Collection
    {
        $tries = $order->attempts()->get();
        if ($tries->isEmpty() && ($order->checkout_url !== null || $order->provider_reference !== null) && Companies::of($order->provider) !== null) {
            $this->row($order, $order->provider_reference ?? self::reference($order, 1));
            $tries = $order->attempts()->get();
        }

        return $this->heal($order) ? $order->attempts()->get() : $tries;
    }

    /** An order that was paid while the earlier version of the site ran, which does not know the tries. */
    private function heal(ShopOrder $order): bool
    {
        return $order->provider_reference !== null && $order->status !== ShopOrder::PENDING
            && $order->attempts()->where('reference', $order->provider_reference)->where('state', '!=', PaymentAttempt::PAID)->update(['state' => PaymentAttempt::PAID, 'paid_at' => $order->paid_at]) > 0;
    }

    /**
     * Those to ask about, newest first. One whose page never opened was never seen by the buyer, so it is asked only if
     * there is no other.
     *
     * @return Collection<int, PaymentAttempt>
     */
    public function toAsk(ShopOrder $order): Collection
    {
        $tries = $this->of($order);
        if ($tries->isEmpty()) {
            $tries = new Collection([$this->row($order, self::reference($order, 1))]);
        }
        $opened = $tries->where('state', '!=', PaymentAttempt::UNOPENED);

        return ($opened->isEmpty() ? $tries : $opened)->reverse()->values();
    }

    /** The try a payment company's notice is about; null when there is no such order. */
    public function find(string $provider, string $reference): ?PaymentAttempt
    {
        $try = PaymentAttempt::query()->where('provider', $provider)->where('reference', $reference)->first();
        if ($try !== null || preg_match('/^'.self::REFERENCE.'([0-9a-f-]{36})(?:-\d{1,3})?$/', $reference, $parts) !== 1) {
            return $try;
        }
        $order = ShopOrder::query()->where('provider', $provider)->where('uuid', $parts[1])->first();

        return $order === null ? null : $this->row($order, $reference);
    }

    /** The buyer complained at their bank, or that ended. The notice only says when to ask. */
    public function disputed(PaymentAttempt $try): void
    {
        if ($try->provider_id === null) {
            $this->ask($try);
        }
        $open = Companies::of($try->provider)?->isDisputed($try) ? 'open' : 'closed';
        if ($try->dispute !== $open) {
            $try->update(['dispute' => $open]);
            $try->order->note($open === 'open' ? 'disputed' : 'dispute_closed');
            if ($open === 'open') {
                $this->alert($try->order, 'The buyer’s bank questions this payment. Open your Paystack account, then Disputes, and answer there before the day it names.');
            }
        }
    }

    /** Tells the owner that money needs a look. No name, address or email of the buyer is in it. */
    public function alert(ShopOrder $order, string $what): void
    {
        // Written down first: what it is about is said only once, so an email that does not leave now has to leave later.
        $alert = Tables::ready('shop_money_alerts') ? rescue(fn () => MoneyAlert::query()->create(['order_id' => $order->id, 'what' => $what])) : null;
        if ($this->tell($order, $what)) {
            $alert?->update(['told_at' => now()]);
        }
    }

    /** The hourly check: warnings whose email did not leave. @return int how many could not even be tried */
    public function resendAlerts(): int
    {
        $failed = 0;
        if (! Tables::ready('shop_money_alerts') || ShopOffice::email() === null) {
            return $failed;
        }
        foreach (MoneyAlert::query()->with('order')->whereNull('told_at')->whereBetween('created_at', [now()->subDays(30), now()->subMinutes(10)])->limit(100)->get() as $alert) {
            try {
                Cache::lock('shop:money-alert:'.$alert->id, 120)->get(function () use ($alert): void {
                    if ($alert->refresh()->told_at === null && $this->tell($alert->order, $alert->what)) {
                        $alert->update(['told_at' => now()]);
                    }
                });
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return $failed;
    }

    private function tell(ShopOrder $order, string $what): bool
    {
        $to = ShopOffice::email();
        if ($to === null) {
            return false;
        }

        return rescue(function () use ($to, $order, $what): bool {
            Mail::to($to)->send(new ShopMoneyAlert($order, $what));

            return true;
        }, false);
    }

    private static function reference(ShopOrder $order, int $number): string
    {
        // The first one as it always was, so the earlier version of the site still understands it.
        return self::REFERENCE.$order->uuid.($number === 1 ? '' : '-'.$number);
    }

    private function row(ShopOrder $order, string $reference): PaymentAttempt
    {
        return PaymentAttempt::query()->createOrFirst(['provider' => $order->provider, 'reference' => $reference], [
            'order_id' => $order->id, 'number' => $this->number($order, $reference), 'page' => $order->checkout_url,
            'state' => $order->status !== ShopOrder::PENDING && $order->provider_reference === $reference ? PaymentAttempt::PAID : PaymentAttempt::OPEN,
            'paid_at' => $order->provider_reference === $reference ? $order->paid_at : null, 'amount_minor' => $order->amount_minor, 'currency' => $order->currency]);
    }

    /** Its own number, unless another try has it. */
    private function number(ShopOrder $order, string $reference): int
    {
        $own = preg_match('/-(\d{1,3})$/', str_replace(self::REFERENCE.$order->uuid, '', $reference), $parts) === 1 ? (int) $parts[1] : 1;
        $used = $order->attempts()->pluck('number')->all();

        return in_array($own, $used, true) ? max($used) + 1 : $own;
    }
}
