<?php

namespace App\Services\Shop\Payments;

use App\Mail\ShopRefunded;
use App\Models\PaymentAttempt;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\Returns\Claims;
use App\Services\Shop\Rewards;
use App\Services\Shop\ShopCheckout;
use App\Support\Money;
use App\Support\ShopSwitch;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Money that goes back to a buyer. Two steps, always by a person: ask(), then send(). Nothing here, and nothing scheduled,
 * starts a refund; the hourly check only finds out how those went that somebody sent. Each is sent once, never again. A DomainException is a sentence for
 * the person at the screen.
 */
final class Refunds
{
    /** The owner's limit for one person alone, by currency. Without one, the owner agrees to every refund. */
    public const LIMIT = 'shop.refund_limit';

    /** Before so many minutes, one the payment company does not show may still be on its way to it. */
    private const LOST_AFTER = 15;

    public function __construct(private readonly ShopCheckout $shop, private readonly Attempts $attempts, private readonly AuditLogger $audit) {}

    public static function on(): bool
    {
        return Attempts::ready() && ShopSwitch::Refunds->isOn();
    }

    /**
     * Writes down that money should go back. Nothing moves yet.
     *
     * @param  int|null  $amount  null for everything that is left
     * @param  string  $key  made with the form, so pressing twice asks once
     */
    public function ask(PaymentAttempt $payment, ?int $amount, string $reason, User $by, bool $putBack, string $key): ShopRefund
    {
        if (! self::on()) {
            throw new DomainException('Giving money back from here is switched off on the Shop page.');
        }
        $refund = DB::transaction(function () use ($payment, $amount, $reason, $by, $putBack, $key): ShopRefund {
            $order = ShopOrder::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $same = ShopRefund::query()->where('uuid', $key)->lockForUpdate()->first();
            if ($same !== null) {
                return $same->order_id === $order->id ? $same : throw new DomainException('Open the order again and try once more.');
            }
            $payment = PaymentAttempt::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! $payment->hasMoney() || ($payment->state === PaymentAttempt::PAID && ! $order->isPaid())) {
                throw new DomainException('There is nothing to give back for this payment.');
            }
            $left = $this->left($payment);
            $amount ??= $left;
            if ($left === 0 || $amount < 1 || $amount > $left) {
                throw new DomainException($left === 0 ? 'Everything of this payment is given back already, or asked for.' : 'That is more than can still be given back.');
            }
            $refund = ShopRefund::query()->create(['uuid' => $key, 'order_id' => $order->id, 'attempt_id' => $payment->id, 'amount_minor' => $amount, 'currency' => $payment->currency, 'reason' => $reason,
                'state' => ShopRefund::ASKED, 'extra' => $payment->state === PaymentAttempt::EXTRA, 'put_back' => $putBack, 'asked_by' => $by->id]);
            $order->note('refund_asked', $by);

            return $refund;
        }, 3);
        if ($refund->wasRecentlyCreated) {
            $this->audit->record('shop.refund_asked', $refund, ['order' => $refund->order->number(), 'amount' => $refund->amount_minor, 'currency' => $refund->currency], $by);
            if ($this->whyNot($refund, $by) !== null) {
                $this->attempts->alert($refund->order, 'A refund of '.$refund->amount().' waits for a yes.');
            }
        }

        return $refund;
    }

    /** Why this person may not send this refund, in words for them; null when they may. */
    public function whyNot(ShopRefund $refund, User $user): ?string
    {
        if (! self::on()) {
            return 'Giving money back from here is switched off on the Shop page.';
        }
        $limit = Setting::uncached(self::LIMIT, [])[$refund->currency] ?? null;
        if (! is_int($limit)) {
            return $user->canAccess('shop.refund-rules') ? null : 'The owner has to agree to this refund.';
        }
        // Everything of this order counts together, so small steps do not walk around the limit.
        $together = (int) ShopRefund::query()->where('order_id', $refund->order_id)->whereIn('state', ShopRefund::COUNTING)->sum('amount_minor');
        if ($together <= $limit) {
            return null;
        }
        if ($refund->asked_by === $user->id) {
            return 'Somebody else has to agree: it is above the limit of '.Money::label($limit, $refund->currency).' for one person.'.($user->canAccess('shop.refund-rules') ? ' You set the limit on the Payments page.' : '');
        }

        return $user->canAccess('shop.refund-approve') ? null : 'It is above the limit. The owner, or somebody who may agree to refunds, has to send it.';
    }

    /** A person pressed the button: now the money goes. */
    public function send(ShopRefund $refund, User $by): void
    {
        // Only one request at a time talks to the payment company about this refund.
        Cache::lock('shop:refund:'.$refund->id, 60)->block(20, function () use ($refund, $by): void {
            $company = Companies::of($refund->attempt->provider);
            if ($company === null || ! $company->isActive()) {
                throw new DomainException('Paystack is not connected, so nothing was sent.');
            }
            DB::transaction(function () use ($refund, $by): void {
                $order = ShopOrder::query()->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
                $locked = ShopRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
                if (! $locked->canBeSent()) {
                    throw new DomainException('This refund is not waiting any more: '.mb_strtolower($locked->stateLabel()).'.');
                }
                if ($no = $this->whyNot($locked, $by)) {
                    throw new DomainException($no);
                }
                $payment = PaymentAttempt::query()->whereKey($locked->attempt_id)->lockForUpdate()->firstOrFail();
                if (! $payment->hasMoney() || $this->counted($payment) > $payment->amount_minor || ($payment->state === PaymentAttempt::PAID && ! $order->isPaid())) {
                    throw new DomainException('That is more than can still be given back.');
                }
                // Written down before the message leaves: whatever happens next, it is known that it may have.
                $locked->update(['state' => ShopRefund::SENDING, 'problem' => null, 'decided_by' => $by->id, 'sent_at' => now()]);
                $order->note('refund_sent', $by);
            }, 3);
            $refund->refresh();
            $this->audit->record('shop.refund_sent', $refund, ['order' => $refund->order->number(), 'amount' => $refund->amount_minor, 'currency' => $refund->currency], $by);
            try {
                $answer = $company->refund($refund);
            } catch (RefundRefused $no) {
                report($no);
                $this->fail($refund, 'refused');
                throw new DomainException(ShopRefund::PROBLEMS['refused'], 0, $no);
            } catch (Throwable $e) {
                report($e);
                $this->problem($refund, 'no_answer');
                throw new DomainException(ShopRefund::PROBLEMS['no_answer'], 0, $e);
            }
            $this->apply($refund, $answer);
        });
        $refund->refresh();
    }

    public function decline(ShopRefund $refund, User $by): void
    {
        $done = DB::transaction(function () use ($refund, $by): bool {
            $order = ShopOrder::query()->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $locked = ShopRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($locked->state !== ShopRefund::ASKED) {
                return false;
            }
            $locked->update(['state' => ShopRefund::DECLINED, 'decided_by' => $by->id]);
            $order->note('refund_declined', $by);
            Claims::refundEnded($locked, false);

            return true;
        }, 3);
        if (! $done) {
            throw new DomainException('This refund is not waiting any more.');
        }
        $this->audit->record('shop.refund_declined', $refund, ['order' => $refund->order->number()], $by);
    }

    /**
     * The owner gave the money back in the payment company's own account; this writes it down. No money moves.
     *
     * @param  PaymentAttempt|null  $payment  which of its payments; null for an order that has none written down
     * @param  int|null  $amount  null for everything that is left
     * @param  string|null  $key  the uuid it gets, so whoever wrote it down finds it again (App\Services\Shop\Returns\Returns)
     * @return bool false when the order is not paid, so nothing was written
     */
    public function byHand(ShopOrder $order, ?PaymentAttempt $payment, ?int $amount, User $by, bool $putBack, ?string $key = null): bool
    {
        if ($payment === null) {
            return $amount === null || $amount === $order->amount_minor ? $this->shop->markRefunded($order, $by, $putBack)
                : throw new DomainException('For this order only the whole amount can be written down. Leave the amount empty.');
        }
        $extra = $payment->state === PaymentAttempt::EXTRA;
        $whole = DB::transaction(function () use ($order, $payment, $extra, $amount, $by, $putBack, $key): ?bool {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $extra && ! $locked->isPaid()) {
                return null;
            }
            if (ShopRefund::query()->where('attempt_id', $payment->id)->whereIn('state', [ShopRefund::ASKED, ...ShopRefund::ON_ITS_WAY])->lockForUpdate()->exists()) {
                throw new DomainException('A refund of this payment is not finished yet. Finish it or say no to it first.');
            }
            $left = $this->left($payment);
            $amount ??= $left;
            if (! $payment->hasMoney() || $amount < 1 || $amount > $left) {
                throw new DomainException('That is more than can still be given back.');
            }
            ShopRefund::query()->create(['uuid' => $key ?? (string) Str::uuid(), 'order_id' => $order->id, 'attempt_id' => $payment->id, 'amount_minor' => $amount, 'currency' => $payment->currency, 'state' => ShopRefund::DONE,
                'extra' => $extra, 'by_hand' => true, 'put_back' => $putBack && ! $extra, 'asked_by' => $by->id, 'decided_by' => $by->id, 'done_at' => now()]);
            PaymentAttempt::query()->whereKey($payment->id)->where('problem', 'refunded_there')->update(['problem' => null]);
            if ($extra || $amount < $left) {
                $locked->note($extra ? 'extra_back' : 'refunded_part', $by);
            }

            return ! $extra && $amount === $left;
        }, 3);
        if ($whole === true) {
            $this->shop->markRefunded($order, $by, $putBack);
        }
        $order->refresh();
        if ($whole === false && ! $extra) {
            Rewards::settle($order);
        }

        return $whole !== null;
    }

    /**
     * The owner looked in the payment company's account and says how a stuck refund ended. No money moves.
     *
     * @param  bool  $went  whether money went back
     * @param  int|null  $amount  how much, when it was not what we asked for
     */
    public function closeByHand(ShopRefund $refund, bool $went, ?int $amount, User $by): void
    {
        DB::transaction(function () use ($refund, $went, $amount, $by): void {
            ShopOrder::query()->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $locked = ShopRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isStuck()) {
                throw new DomainException('This refund is not waiting for you.');
            }
            if ($went && $amount !== null) {
                if ($amount < 1 || $amount > $this->left($locked->attempt) + $locked->amount_minor) {
                    throw new DomainException('That is more than can still be given back.');
                }
                $locked->update(['amount_minor' => $amount]);
                ShopReturn::refundWas($locked, $amount, $by);
            }
        }, 3);
        $refund->refresh();
        $this->audit->record('shop.refund_closed', $refund, ['order' => $refund->order->number(), 'money_went_back' => $went, 'amount' => $refund->amount_minor, 'currency' => $refund->currency, 'was' => $refund->problem], $by);
        $went ? $this->done($refund) : $this->fail($refund, 'closed');
        $refund->refresh();
    }

    /** Asks the payment company how a refund stands. Safe to call any number of times; it never sends money. */
    public function check(ShopRefund $refund): void
    {
        $sent = $refund->sent_at;
        $late = $refund->state === ShopRefund::SENDING && $sent?->lt(now()->subMinutes(self::LOST_AFTER));
        try {
            $answer = Companies::of($refund->attempt->provider)?->refundNow($refund);
        } catch (RefundUnclear) {
            if ($late) {
                $this->problem($refund, 'unknown');
            }

            return;
        } catch (Throwable $e) {
            if ($refund->state === ShopRefund::SENDING) {
                $this->problem($refund, 'no_answer');
            }
            throw $e;
        }
        if ($answer !== null) {
            $this->apply($refund, $answer);
        } elseif ($late) {
            $this->fail($refund, 'not_there', $sent);
        }
    }

    /** The payment company has news about refunds of this payment. The notice only says when to ask. */
    public function notice(PaymentAttempt $payment, bool $done): void
    {
        $ours = $payment->refunds()->where('by_hand', false)->where('state', '!=', ShopRefund::DECLINED)->where('state', '!=', ShopRefund::ASKED)->get();
        foreach ($ours as $refund) {
            if (in_array($refund->state, ShopRefund::ON_ITS_WAY, true) || $refund->canStillTurnOut()) {
                $this->check($refund);
            }
        }
        if ($done && $ours->isEmpty() && $payment->hasMoney() && ! $payment->refunds()->where('by_hand', true)->exists()) {
            $payment->update(['problem' => 'refunded_there']);
        }
    }

    /** The hourly check: how sent refunds went, and emails that did not leave. @return int how many got no answer */
    public function reconcile(): int
    {
        $failed = 0;
        foreach (ShopRefund::query()->with(['attempt', 'order'])->whereIn('state', ShopRefund::ON_ITS_WAY)->lazyById(100) as $refund) {
            try {
                if (Companies::of($refund->attempt->provider)?->isActive()) {
                    $this->check($refund);
                }
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }
        // Given back completely, but the server stopped before the order was closed.
        $open = ShopRefund::query()->with('order')->where('state', ShopRefund::DONE)->where('extra', false)->whereHas('order', fn ($q) => $q->where('status', ShopOrder::PAID))->get();
        $failed += $this->each($open, fn (ShopRefund $refund) => $this->close($refund));
        $untold = ShopRefund::query()->with('order')->where('state', ShopRefund::DONE)->where('by_hand', false)->whereNull('told_at')->whereBetween('done_at', [now()->subDays(7), now()->subMinutes(10)])->limit(100)->get();
        // Read again first: two checks at the same time send an email only once.
        $failed += $this->each($untold, fn (ShopRefund $refund) => Cache::lock('shop:refund-told:'.$refund->id, 120)->get(fn () => $refund->refresh()->told_at === null ? $this->tell($refund) : null));

        return $failed;
    }

    /**
     * One that breaks never stops the others.
     *
     * @param  iterable<ShopRefund>  $refunds
     * @param  callable(ShopRefund): mixed  $work
     */
    private function each(iterable $refunds, callable $work): int
    {
        $failed = 0;
        foreach ($refunds as $refund) {
            try {
                $work($refund);
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return $failed;
    }

    /** What the payment company says is written down. It comes in any order and any number of times. */
    private function apply(ShopRefund $refund, RefundAnswer $answer): void
    {
        ShopRefund::query()->whereKey($refund->id)->whereNull('provider_id')->update(['provider_id' => $answer->id]);
        if ($answer->amount !== $refund->amount_minor || $answer->currency !== $refund->currency) {
            $this->move($refund, ['state' => ShopRefund::SENT]);
            $this->problem($refund, 'amount');

            return;
        }
        match ($answer->status) {
            RefundAnswer::DONE => $this->done($refund),
            RefundAnswer::FAILED => $this->fail($refund, 'bank'),
            RefundAnswer::ATTENTION => $this->move($refund, ['state' => ShopRefund::SENT]) && $this->problem($refund, 'attention'),
            default => $this->move($refund, ['state' => ShopRefund::SENT, 'problem' => null]),
        };
        $refund->refresh();
    }

    private function done(ShopRefund $refund): void
    {
        if (! $this->move($refund, ['state' => ShopRefund::DONE, 'problem' => null, 'done_at' => now()])) {
            return;
        }
        $refund->refresh();
        $this->audit->record('shop.refund_done', $refund, ['order' => $refund->order->number(), 'amount' => $refund->amount_minor, 'currency' => $refund->currency]);
        if ($refund->extra || ! $this->close($refund)) {
            $refund->order->note($refund->extra ? 'extra_back' : 'refunded_part', $refund->decider);
            Rewards::settle($refund->order);
        }
        $this->tell($refund);
    }

    /** An order is refunded once all of its money went back. */
    private function close(ShopRefund $refund): bool
    {
        $back = (int) ShopRefund::query()->where('attempt_id', $refund->attempt_id)->where('state', ShopRefund::DONE)->sum('amount_minor');

        return $back >= $refund->order->amount_minor && $this->shop->markRefunded($refund->order, $refund->decider, $refund->put_back);
    }

    private function fail(ShopRefund $refund, string $problem, ?\DateTimeInterface $sent = null): void
    {
        if ($this->move($refund, ['state' => ShopRefund::FAILED, 'problem' => $problem], $sent)) {
            $refund->refresh();
            $refund->order->note('refund_failed');
            $this->audit->record('shop.refund_failed', $refund, ['order' => $refund->order->number(), 'why' => $problem]);
            $this->attempts->alert($refund->order, 'A refund of '.$refund->amount().' did not go through. '.ShopRefund::PROBLEMS[$problem]);
        }
    }

    private function problem(ShopRefund $refund, string $problem): bool
    {
        $new = ShopRefund::query()->whereKey($refund->id)->whereIn('state', ShopRefund::ON_ITS_WAY)
            // "No answer" says less than what is known already.
            ->where(fn ($q) => $q->whereNull('problem')->when($problem !== 'no_answer', fn ($q) => $q->orWhere('problem', '!=', $problem)))->update(['problem' => $problem]) > 0;
        $refund->refresh();
        if ($new && $problem !== 'no_answer') {
            $this->attempts->alert($refund->order, 'A refund of '.$refund->amount().' needs a look. '.ShopRefund::PROBLEMS[$problem]);
        }

        return $new;
    }

    /**
     * Moves a refund on from where it was sent, once, however many answers come at the same time.
     *
     * @param  array<string, mixed>  $values
     * @param  \DateTimeInterface|null  $sent  only if nobody pressed the button again since
     */
    private function move(ShopRefund $refund, array $values, ?\DateTimeInterface $sent = null): bool
    {
        return DB::transaction(function () use ($refund, $values, $sent): bool {
            ShopOrder::query()->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $locked = ShopRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $open = in_array($locked->state, ShopRefund::ON_ITS_WAY, true) || ($locked->canStillTurnOut() && $values['state'] !== ShopRefund::FAILED);
            if (! $open || ($sent !== null && ! $locked->sent_at?->equalTo($sent))) {
                return false;
            }
            $locked->update($values);
            if (in_array($values['state'], [ShopRefund::DONE, ShopRefund::FAILED], true)) {
                Claims::refundEnded($locked, $values['state'] === ShopRefund::DONE);
            }

            return true;
        }, 3);
    }

    private function tell(ShopRefund $refund): void
    {
        try {
            Mail::to($refund->order->email)->send(new ShopRefunded($refund));
        } catch (Throwable $e) {
            report($e);

            return;
        }
        $refund->update(['told_at' => now()]);
        $refund->order->note('refund_told');
    }

    /** Read with a lock, so two people asking at once cannot both take the last of it. */
    private function counted(PaymentAttempt $payment): int
    {
        return (int) ShopRefund::query()->where('attempt_id', $payment->id)->whereIn('state', ShopRefund::COUNTING)->lockForUpdate()->get()->sum('amount_minor');
    }

    private function left(PaymentAttempt $payment): int
    {
        return max(0, $payment->amount_minor - $this->counted($payment));
    }
}
