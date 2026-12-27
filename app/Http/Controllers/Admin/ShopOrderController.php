<?php

namespace App\Http\Controllers\Admin;

use App\Models\OrderArtwork;
use App\Models\PaymentAttempt;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopReturn;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\OrderList;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Returns\Worth;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\ShopFigures;
use App\Services\Shop\Stock;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Money;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** What was bought: who to send parcels to, refunds, and the shop's delivery prices. */
class ShopOrderController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ShopCheckout $shop) {}

    public function index(Request $request): View
    {
        Gate::authorize('shop.orders');
        $list = new OrderList($request, is_string($find = $request->input('find')) ? trim($find) : '');
        $desk = OrderDesk::isOn();
        $orders = $list->orders(Gate::allows('shop.customers'))->with('items')->paginate(50)->appends($list->query());

        return view('admin.shop.orders', [
            'orders' => $orders,
            'desk' => $desk,
            'list' => $list,
            'toSend' => $list->chosen['show'] === 'to-send',
            'find' => $list->find,
            'waiting' => OrderList::count('to-send'),
            'problems' => Parcels::isOn() ? OrderList::count('problems') : 0,
            'held' => $desk ? OrderList::count('held') : 0,
            'tags' => $desk ? OrderDesk::tags(array_values($orders->getCollection()->map(fn (ShopOrder $o) => (int) $o->id)->all())) : collect(),
            'allTags' => $desk ? DB::table('shop_order_tags')->distinct()->orderBy('tag')->pluck('tag') : collect(),
            'people' => $desk ? OrderDesk::people() : collect(),
            'products' => OrderList::products(),
            'month' => collect(app(ShopFigures::class)->sales(now('UTC')->startOfMonth(), now('UTC'))),
        ]);
    }

    public function show(ShopOrder $order): View
    {
        Gate::authorize('shop.orders');

        return view('admin.shop.order', ['order' => $order->load(Tables::ready('designs') ? ['items.artwork', 'items.product'] : ['items']), 'events' => Stock::ready() ? $order->events()->with('user:id,name')->get() : collect()]);
    }

    /** An own design in an order: its picture, or a file for the printer. */
    public function design(ShopOrder $order, ShopOrderItem $item, string $side, string $type): BinaryFileResponse
    {
        Gate::authorize('shop.orders');
        // The files for the printer only for the people who make things; the picture for everybody who sees orders.
        abort_unless($type === 'picture' || Gate::allows('shop.production'), 403);
        $artwork = $item->order_id === $order->id ? $item->artwork : null;
        abort_unless($artwork !== null && in_array($side, $artwork->sides(), true), 404);
        $disk = Storage::disk('local');
        $path = $type === 'picture' ? $artwork->picturePath($side) : $artwork->printPath($side, $type);
        abort_unless($disk->exists($path) && ($type === 'picture' || $artwork->isIntact()), 404);
        $headers = ['Content-Type' => OrderArtwork::TYPES[$type] ?? 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($type === 'picture') {
            return response()->file($disk->path($path), $headers);
        }
        $name = ($item->sku ?? $item->product->slug ?? 'design').'-'.$order->number().'-'.str_replace('_', '-', $side).'.'.$type;

        return response()->download($disk->path($path), (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), $headers);
    }

    public function prints(ShopOrder $order): RedirectResponse
    {
        Gate::authorize('shop.orders');
        abort_unless(Gate::any(OrderDesk::WORK), 403);
        abort_unless(Tables::ready('designs') && $order->isPaid(), 409);
        $this->shop->retryPrintFiles($order);

        return redirect()->route('admin.shop.order', $order)->with('message', 'The files are being made again. Open this page in a few minutes.');
    }

    public function sent(Request $request, ShopOrder $order): RedirectResponse
    {
        Gate::authorize('shop.send');
        $data = $request->validate(['tracking' => ['nullable', 'string', 'max:200', 'not_regex:/[\x00-\x1F\x7F]/']]);
        abort_unless($order->isPaid() && $order->needs_delivery, 409);
        $first = $order->toSend();
        $told = $this->shop->markSent($order, $data['tracking'] ?? null, $request->user());
        abort_if($told === null, 409);
        $this->audit->record('shop.order_sent', $order);
        $message = ! $first ? 'Saved.' : ($told ? 'Marked as sent. We emailed the buyer.' : 'Marked as sent, but the email to the buyer did not leave. Tell them yourself.');

        return $this->back($order)->with('message', $message);
    }

    /** Before anything left: nothing is sent, the pieces go back into the stock, and the money goes the way of every refund. */
    public function cancel(Request $request, ShopOrder $order, Returns $returns): RedirectResponse
    {
        abort_unless(Returns::ready(), 404);
        Gate::authorize('shop.orders');
        // It accepts a withdrawal and gives money back, so it needs the rights for both.
        Gate::authorize('shop.care');
        Gate::authorize('shop.refund');
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $data = $request->validate(['reason' => ['required', Rule::in(array_keys(ShopReturn::BY_SHOP))], 'answer' => ['nullable', 'string', 'max:2000'], 'sure' => ['accepted']],
            ['reason.*' => 'Choose why.', 'answer.*' => 'Write 2,000 letters at most.', 'sure.*' => 'Tick that you want to cancel it.']);
        try {
            $return = $returns->cancelOrder($order, $data['reason'], $data['answer'] ?? null, $user);
        } catch (\DomainException|ValidationException $no) {
            return $this->back($order)->withInput()->withErrors(['cancel' => $no->getMessage()]);
        }
        $this->audit->record('shop.order_cancelled', $order, ['reason' => $data['reason'], 'number' => $return->number], $user);

        $work = array_column(Supply::toStop($order), 0);

        return redirect()->route('admin.shop.returns.show', $return)->with('message', 'Cancelled. We send nothing of it, and the pieces are for sale again. '.($work === [] ? '' : 'Stop the work on it: '.implode(', ', $work).'. ').match (true) {
            $return->refund_key !== null => 'No money moved yet: open the order and give it back there.',
            $return->canBeSettled() && Worth::of($return)->left === 0 => 'Its money was asked for before, and that is not finished: open the order and finish it there.',
            $return->canBeSettled() => Refunds::on() ? 'The money still has to go back: see below.' : 'Now give the money back in your Paystack account, and then write it down here.',
            default => 'The buyer paid nothing, so no money goes back.',
        });
    }

    /** The money went back in the Paystack account; this records it here, and closes the downloads once all of it did. */
    public function refunded(Request $request, ShopOrder $order, Refunds $refunds, Attempts $attempts): RedirectResponse
    {
        Gate::authorize('shop.refund');
        $request->merge(['amount' => Money::typed($request->input('amount'), $order->currency)]);
        $data = $request->validate(ShopRefundController::amount() + ['payment' => ['nullable', 'integer']], ShopRefundController::WORDS);
        $payments = Attempts::ready() ? $attempts->of($order)->filter(fn (PaymentAttempt $one) => $one->hasMoney()) : collect();
        $payment = isset($data['payment']) ? $payments->firstWhere('id', (int) $data['payment']) : $payments->firstWhere('state', PaymentAttempt::PAID);
        abort_if(isset($data['payment']) && $payment === null, 404);
        if (! isset($data['payment']) && $payments->count() > 1) {
            return $this->back($order)->withErrors(['refund' => 'This order was paid twice. Say which payment you gave back.']);
        }
        try {
            if ($refunds->byHand($order, $payment, isset($data['amount']) ? Money::minor($data['amount']) : null, $request->user(), $request->boolean('put_back') && Gate::allows('shop.stock'))) {
                $this->audit->record('shop.order_refunded', $order, $payment?->state === PaymentAttempt::EXTRA ? ['second_payment' => true] : []);
            }
        } catch (\DomainException $no) {
            return $this->back($order)->withErrors(['refund' => $no->getMessage()]);
        }

        return $this->back($order)->with('message', $payment?->state === PaymentAttempt::EXTRA ? 'Recorded. The order stays as it is.' : ($order->isPaid() ? 'Recorded. The order stays open, because only a part was given back.' : 'Recorded. The downloads of this order are closed.'));
    }

    public function resend(ShopOrder $order): RedirectResponse
    {
        Gate::authorize('shop.customers');
        abort_unless($order->isPaid(), 409);
        $back = $this->back($order);

        return $this->shop->sendReceipt($order) ? $back->with('message', 'The receipt was sent again.') : $back->withErrors(['email' => 'The email did not leave. Email may not be working.']);
    }

    public function switches(Request $request): RedirectResponse
    {
        Gate::authorize('shop.settings');
        $known = array_column(ShopSwitch::cases(), 'value');
        $data = $request->validate(['switches' => ['required', 'array:'.implode(',', $known)], 'switches.*' => ['required', 'boolean']]);
        foreach (ShopSwitch::cases() as $switch) {
            $on = isset($data['switches'][$switch->value]) ? (bool) $data['switches'][$switch->value] : $switch->isOn();
            if ($on !== $switch->isOn()) {
                Setting::put($switch->key(), $on, $request->user()->id);
                $this->audit->record('shop.switch_changed', null, ['switch' => $switch->value, 'on' => $on]);
            }
        }

        return redirect()->route('admin.shop')->with('message', 'Saved.');
    }

    public function settings(Request $request): RedirectResponse
    {
        Gate::authorize('shop.settings');
        $request->merge(['delivery' => Money::typedAll((array) $request->input('delivery', []))]);
        $data = $request->validate([
            'delivery' => ['nullable', 'array:'.Shop::HOME.','.Shop::ABROAD],
            'delivery.*' => ['array:'.implode(',', array_keys(Money::WORLD))],
            'delivery.*.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
            'notify' => ['nullable', 'string', 'max:255', 'email:rfc'],
            'terms' => ['nullable', 'string', 'max:3000'],
            'charge_usd' => ['nullable', 'boolean'],
        ], ['delivery.*.*.numeric' => 'Write the price like 39.99.', 'delivery.*.*.decimal' => 'Write the price like 39.99.']);
        $values = [
            'shop.delivery' => collect([Shop::HOME, Shop::ABROAD])->mapWithKeys(fn (string $zone) => [$zone => array_map(fn ($price) => Money::minor($price),
                array_filter($data['delivery'][$zone] ?? [], fn ($price) => $price !== null && $price !== ''))])->all(),
            'shop.notify_email' => $data['notify'] ?? null,
            'shop.terms' => trim(str_replace("\r\n", "\n", (string) ($data['terms'] ?? ''))) ?: null,
        ];
        // The same switch as on the Membership screen, for the people who may change that one.
        if ($request->has('charge_usd') && Gate::allows('membership.manage')) {
            $values['membership.charge_usd'] = $request->boolean('charge_usd');
        }
        $changed = array_filter($values, fn ($value, $key) => Setting::get($key) !== $value, ARRAY_FILTER_USE_BOTH);
        foreach ($changed as $key => $value) {
            Setting::put($key, $value, $request->user()->id);
        }
        if ($changed !== []) {
            $this->audit->record('shop.settings_changed', null, ['settings' => array_keys($changed)]);
        }

        return redirect()->route('admin.shop')->with('message', 'Saved.');
    }

    /** Somebody may send or refund without the right to look at orders. */
    private function back(ShopOrder $order): RedirectResponse
    {
        return Gate::allows('shop.orders') ? redirect()->route('admin.shop.order', $order) : redirect()->back();
    }
}
