<?php

namespace App\Http\Controllers\Admin;

use App\Models\PaymentAttempt;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Payments\Refunds;
use App\Support\Money;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

/** Giving money back: first ask, then a person who may presses the button. */
final class ShopRefundController
{
    public function __construct(private readonly Refunds $refunds, private readonly Attempts $attempts) {}

    public function ask(Request $request, ShopOrder $order): RedirectResponse
    {
        abort_unless(Attempts::ready(), 404);
        Gate::authorize('shop.refund');
        $request->merge(['amount' => Money::typed($request->input('amount'), $order->currency)]);
        $data = $request->validate(self::amount() + ['reason' => ['required', 'string', 'max:200'], 'key' => ['required', 'uuid'], 'payment' => ['nullable', 'integer']], self::WORDS + ['reason.required' => 'Write why. Only staff see it.']);
        $payments = $this->attempts->of($order);
        $payment = isset($data['payment']) ? $payments->find((int) $data['payment']) : $payments->firstWhere('state', PaymentAttempt::PAID);
        abort_if(isset($data['payment']) && $payment === null, 404);
        if ($payment === null) {
            return back()->withInput()->withErrors(['refund' => 'There is nothing to give back for this order.']);
        }

        return $this->run(function () use ($data, $payment, $request): string {
            $refund = $this->refunds->ask($payment, isset($data['amount']) ? Money::minor($data['amount']) : null, $data['reason'], $request->user(), $request->boolean('put_back') && Gate::allows('shop.stock'), $data['key']);

            return $this->refunds->whyNot($refund, $request->user()) === null ? 'Written down. No money moved yet: press the button below to give it back.' : 'Asked for. No money moves until somebody agrees.';
        });
    }

    public function send(Request $request, ShopRefund $refund): RedirectResponse
    {
        $this->mayDecide();

        return $this->run(function () use ($request, $refund): string {
            $this->refunds->send($refund, $request->user());

            return match (true) {
                $refund->state === ShopRefund::DONE => 'The money was given back.',
                $refund->problem !== null => ShopRefund::PROBLEMS[$refund->problem] ?? 'It needs a look.',
                $refund->state === ShopRefund::FAILED => 'It could not be given back.',
                default => 'Paystack is giving the money back. We email the buyer when it is done.',
            };
        });
    }

    /** Asks Paystack how it stands. Never sends it again. */
    public function check(ShopRefund $refund): RedirectResponse
    {
        $this->mayDecide();

        return $this->run(function () use ($refund): string {
            try {
                $this->refunds->check($refund);
            } catch (Throwable $e) {
                report($e);
                throw new DomainException(ShopRefund::PROBLEMS['no_answer'], 0, $e);
            }

            return ShopRefund::PROBLEMS[$refund->refresh()->problem] ?? 'It stands so: '.mb_strtolower($refund->stateLabel()).'.';
        });
    }

    /** The owner says how a stuck refund ended, after looking in the Paystack account. */
    public function close(Request $request, ShopRefund $refund): RedirectResponse
    {
        abort_unless(Attempts::ready(), 404);
        Gate::authorize('shop.refund-rules');
        $request->merge(['amount' => Money::typed($request->input('amount'), $refund->currency)]);
        $data = $request->validate(self::amount() + ['went' => ['required', 'in:yes,no']], self::WORDS + ['went.*' => 'Say whether the money went back.']);

        return $this->run(function () use ($data, $refund, $request): string {
            $this->refunds->closeByHand($refund, $data['went'] === 'yes', isset($data['amount']) ? Money::minor($data['amount']) : null, $request->user());

            return 'Written down.';
        });
    }

    public function decline(Request $request, ShopRefund $refund): RedirectResponse
    {
        $this->mayDecide();

        return $this->run(function () use ($request, $refund): string {
            $this->refunds->decline($refund, $request->user());

            return 'Said no. No money moved.';
        });
    }

    public const WORDS = ['amount.*' => 'Write the amount like 39.99, or leave it empty for everything.'];

    /** @return array<string, list<string>> */
    public static function amount(): array
    {
        return ['amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000']];
    }

    private function mayDecide(): void
    {
        abort_unless(Attempts::ready(), 404);
        abort_unless(Gate::any(['shop.refund', 'shop.refund-approve']), 403);
    }

    /** @param  callable(): string  $do */
    private function run(callable $do): RedirectResponse
    {
        try {
            return back()->with('message', $do());
        } catch (DomainException $no) {
            return back()->withInput()->withErrors(['refund' => $no->getMessage()]);
        } catch (LockTimeoutException) {
            return back()->withErrors(['refund' => 'Somebody else is sending this refund now. Wait a moment and look at the order again.']);
        }
    }
}
