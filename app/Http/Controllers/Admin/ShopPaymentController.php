<?php

namespace App\Http\Controllers\Admin;

use App\Models\PaymentAttempt;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Services\AuditLogger;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\ShopCheckout;
use App\Support\Money;
use App\Support\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Throwable;

/** Every payment and refund of the shop, what needs a look, and the owner's limit for refunds. */
final class ShopPaymentController
{
    public const SHOW = ['all' => 'All', PaymentAttempt::PAID => 'Paid', PaymentAttempt::OPEN => 'Not finished', PaymentAttempt::FAILED => 'Declined', PaymentAttempt::EXTRA => 'Paid twice'];

    public function __construct(private readonly AuditLogger $audit, private readonly ShopCheckout $shop) {}

    public function index(Request $request): View
    {
        $this->allow();
        $show = is_string($show = $request->query('show')) && isset(self::SHOW[$show]) ? $show : 'all';
        $find = is_string($find = $request->input('find')) ? trim($find) : '';

        return view('admin.shop.payments', [
            'payments' => PaymentAttempt::query()->with(['order', 'refunds'])->when($show !== 'all', fn ($q) => $q->where('state', $show))->when($find !== '', fn ($q) => $this->find($q, $find))
                ->latest('id')->paginate(50)->withQueryString(),
            'show' => $show, 'find' => $find,
            'toLookAt' => self::payments()->with(['order', 'refunds'])->latest('id')->limit(100)->get(),
            'refunds' => self::refunds()->with(['order', 'attempt'])->latest('id')->limit(100)->get(),
            'fees' => PaymentAttempt::query()->whereNotNull('fee_minor')->where('provider', '!=', 'practice')->where('paid_at', '>=', now('UTC')->startOfMonth())->selectRaw('currency, SUM(fee_minor) AS total')->groupBy('currency')->orderBy('currency')->pluck('total', 'currency'),
            'limit' => (array) Setting::get(Refunds::LIMIT, []),
            'gateway' => Shop::gateway(),
        ]);
    }

    /** Asks Paystack about one payment now, instead of waiting for the hourly check. */
    public function check(PaymentAttempt $payment): RedirectResponse
    {
        $this->allow();
        // It can pay an order, so reading is not enough: an auditor changes nothing.
        Gate::authorize('shop.refund');
        try {
            $paid = $this->shop->settle($payment);
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('admin.shop.payments')->withErrors(['payment' => PaymentAttempt::PROBLEMS[$payment->refresh()->problem ?? 'no_answer'] ?? PaymentAttempt::PROBLEMS['no_answer']]);
        }

        return redirect()->route('admin.shop.payments')->with('message', $paid ? 'Paystack says it is paid. The order is up to date.' : 'Paystack says it is not paid.');
    }

    public function limit(Request $request): RedirectResponse
    {
        abort_unless(Attempts::ready(), 404);
        Gate::authorize('shop.refund-rules');
        $request->merge(['limit' => Money::typedAll((array) $request->input('limit', []))]);
        $data = $request->validate(['limit' => ['present', 'array:'.implode(',', array_keys(Money::WORLD))], 'limit.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000']],
            ['limit.*.*' => 'Write the amount like 5000 or 39.99.']);
        $limit = CheckoutSettingsController::money($data['limit']);
        if ($limit !== (array) Setting::uncached(Refunds::LIMIT, [])) {
            Setting::put(Refunds::LIMIT, $limit, $request->user()->id);
            $this->audit->record('shop.refund_limit_changed', null, ['limit' => $limit]);
        }

        return redirect()->route('admin.shop.payments')->with('message', 'Saved.');
    }

    /** How many payments and refunds need somebody now. */
    public static function waiting(): int
    {
        return Attempts::ready() ? self::payments()->count() + self::refunds()->count() : 0;
    }

    /** @return Builder<PaymentAttempt> */
    private static function payments(): Builder
    {
        return PaymentAttempt::query()->where(fn ($q) => $q->whereNotNull('problem')->orWhere('dispute', 'open')
            ->orWhere(fn ($q) => $q->where('state', PaymentAttempt::EXTRA)->whereRaw('amount_minor > (select coalesce(sum(r.amount_minor), 0) from shop_refunds r where r.attempt_id = payment_attempts.id and r.state = ?)', [ShopRefund::DONE])));
    }

    /** Those that wait, those with a problem, and for a month those that failed and were not asked for again. @return Builder<ShopRefund> */
    private static function refunds(): Builder
    {
        return ShopRefund::query()->where(fn ($q) => $q->where('state', ShopRefund::ASKED)
            ->orWhere(fn ($q) => $q->whereIn('state', ShopRefund::ON_ITS_WAY)->whereNotNull('problem'))
            ->orWhere(fn ($q) => $q->where('state', ShopRefund::FAILED)->where('updated_at', '>', now()->subDays(30))
                ->whereRaw('not exists (select 1 from shop_refunds later where later.attempt_id = shop_refunds.attempt_id and later.id > shop_refunds.id)')));
    }

    /** By order number, by what Paystack calls it, or by the buyer's whole email address for people who may see buyers. @param  Builder<PaymentAttempt>  $payments */
    private function find(Builder $payments, string $find): void
    {
        $orders = ShopOrder::query()->found($find, Gate::allows('shop.customers'))->select('id');
        $payments->where(fn ($q) => $q->whereIn('order_id', $orders)->orWhere('reference', $find)->orWhere('provider_id', $find));
    }

    private function allow(): void
    {
        Gate::authorize('shop.orders');
        Gate::authorize('shop.money');
        abort_unless(Attempts::ready(), 404);
    }
}
