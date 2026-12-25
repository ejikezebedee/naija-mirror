<?php

namespace App\Http\Controllers\Admin;

use App\Models\ProductionJob;
use App\Models\ProductMaking;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\SupplierOrder;
use App\Services\AuditLogger;
use App\Services\Shop\Suppliers\Channels;
use App\Services\Shop\Suppliers\Production;
use App\Services\Shop\Suppliers\SupplierOrders;
use App\Services\Shop\Suppliers\SupplierOrderSheet;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Money;
use App\Support\ShopSwitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Orders at suppliers for customers' orders: choose, approve, send, and follow them. */
final class SupplierOrderController
{
    public function __construct(private readonly SupplierOrders $orders, private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->maySee();
        $show = is_string($s = $request->query('show')) && ($s === 'late' || isset(SupplierOrder::STATUSES[$s])) ? $s : null;

        return view('admin.shop.supplier-orders', [
            'orders' => SupplierOrder::query()->with(['supplier', 'lines', 'order'])->when($show === 'late', fn ($q) => $q->late())->when($show !== null && $show !== 'late', fn ($q) => $q->where('status', $show))->orderByDesc('id')->paginate(50)->withQueryString(),
            'show' => $show, 'counts' => SupplierOrder::query()->toBase()->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status'), 'late' => SupplierOrder::query()->late()->count(),
            'refunded' => SupplierOrder::query()->with('supplier')->whereIn('status', ['approved', ...SupplierOrder::RUNNING])->whereHas('order', fn ($q) => $q->where('status', '!=', ShopOrder::PAID))->get(),
            'waiting' => $this->waiting(), 'toPay' => $this->orders->toPay(),
        ]);
    }

    /**
     * Paid orders with a customer's own design that nobody has started to make.
     *
     * @return \Illuminate\Support\Collection<int, ShopOrder>
     */
    private function waiting(): \Illuminate\Support\Collection
    {
        return ShopOrder::query()->with('items')->where('status', ShopOrder::PAID)->where('needs_delivery', true)->whereNull('sent_at')
            ->whereIn('id', ShopOrderItem::query()->whereNotNull('artwork_id')->whereNotIn('id', ProductionJob::query()->where('status', '!=', 'cancelled')->whereNotNull('item_id')->select('item_id'))
                ->whereNotIn('id', \App\Models\SupplierOrderLine::query()->whereHas('supplierOrder', fn ($q) => $q->whereNotIn('status', SupplierOrder::ENDED))->select('item_id'))->select('order_id'))
            ->orderBy('paid_at')->limit(50)->get();
    }

    /** Who makes or sends what of one customer's order. */
    public function plan(ShopOrder $order): View
    {
        abort_unless(Supply::isOn(), 404);
        Gate::authorize('shop.orders');
        abort_unless(Gate::any(['shop.purchases', 'shop.supply_approve', 'shop.production']), 403);
        $items = $order->items()->with('product')->get()->filter(fn (ShopOrderItem $item) => SupplierOrders::canBeSupplied($order, $item))->values();
        $buys = Gate::allows('shop.purchases');

        return view('admin.shop.supply-plan', [
            'order' => $order, 'items' => $items, 'free' => $this->orders->free($items), 'good' => Production::good($items),
            'choices' => $buys ? $items->mapWithKeys(fn (ShopOrderItem $item) => [$item->id => $this->orders->choices($item)])->all() : [],
            'supplierOrders' => Gate::any(['shop.purchases', 'shop.supply_approve']) ? SupplierOrder::query()->with(['supplier', 'lines'])->where('order_id', $order->id)->orderBy('id')->get() : collect(),
            'jobs' => ProductionJob::query()->with(['supplier', 'again'])->where('order_id', $order->id)->orderBy('id')->get(),
            'made' => ProductMaking::query()->whereIn('product_id', $items->pluck('product_id')->filter())->pluck('product_id')->flip(),
        ]);
    }

    public function split(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->mayBuy();
        Gate::authorize('shop.orders');
        $data = $request->validate(['lines' => ['required', 'array', 'max:100'], 'lines.*' => ['array:supplier,quantity'], 'lines.*.supplier' => ['nullable', 'integer'], 'lines.*.quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'form' => ['required', 'uuid']],
            ['lines.*.quantity.*' => 'Write whole numbers.', 'form.*' => 'Open this page again and repeat it.']);
        $chosen = [];
        foreach ($data['lines'] as $id => $line) {
            if (($line['supplier'] ?? null) !== null && (int) ($line['quantity'] ?? 0) > 0) {
                $chosen[(int) $id] = ['supplier' => (int) $line['supplier'], 'quantity' => (int) $line['quantity']];
            }
        }
        $made = $this->orders->split($order, $chosen, $data['form'], $request->user());
        $to = count($made) === 1 ? redirect()->route('admin.shop.supplier-orders.show', $made[0]) : redirect()->route('admin.shop.order.supply', $order);

        return $to->with('message', $made === [] ? 'This was written down already.' : 'Written down. Check the costs, then approve it. Nothing was sent.');
    }

    public function show(SupplierOrder $supplierOrder): View
    {
        $this->maySee();

        return view('admin.shop.supplier-order', ['o' => $supplierOrder->load(['supplier', 'order', 'lines.item', 'jobs.again', 'events.user']), 'channel' => Channels::of($supplierOrder->supplier->channel), 'direct' => ShopSwitch::DirectSupply->isOn(), 'address' => Supply::address()]);
    }

    public function update(Request $request, SupplierOrder $supplierOrder): RedirectResponse
    {
        $this->mayBuy();
        $currency = is_string($c = $request->input('currency')) ? $c : '';
        $request->merge(['delivery' => Money::typed($request->input('delivery'), $currency), 'unit' => Money::typedAll((array) $request->input('unit', []), $currency)]);
        $price = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'];
        $data = $request->validate(['currency' => ['required', Rule::in(array_keys(Money::CURRENCIES))], 'delivery' => $price, 'unit' => ['nullable', 'array'], 'unit.*' => $price, 'ship_to' => ['required', Rule::in(['shop', 'buyer'])], 'note' => ['nullable', 'string', 'max:1000']],
            ['delivery.*' => 'Write the cost like 4.99, 0 when it is free.', 'unit.*.*' => 'Write the cost like 4.99, 0 when it is free.']);
        if ($data['ship_to'] === 'buyer' && ! ShopSwitch::DirectSupply->isOn()) {
            return redirect()->back()->withInput()->withErrors(['ship_to' => 'Parcels straight to the buyer are switched off on the Shop page.']);
        }
        if ($data['ship_to'] === 'buyer' && $supplierOrder->order->pickup !== null) {
            return redirect()->back()->withInput()->withErrors(['ship_to' => 'The buyer collects this order. Let it come to you first.']);
        }
        $this->orders->change($supplierOrder, ['currency' => $data['currency'], 'delivery_minor' => isset($data['delivery']) ? Money::minor($data['delivery']) : null, 'ship_to' => $data['ship_to'], 'note' => $data['note'] ?? null],
            array_map(fn ($unit) => $unit === null ? null : Money::minor($unit), $data['unit'] ?? []), $request->user());

        return $this->back($supplierOrder, 'Saved.');
    }

    public function dropLine(Request $request, SupplierOrder $supplierOrder, int $line): RedirectResponse
    {
        $this->mayBuy();
        $customer = $supplierOrder->order_id;
        $gone = $this->orders->dropLine($supplierOrder, $line, $request->user());

        return $gone ? redirect()->route('admin.shop.order.supply', $customer)->with('message', 'Removed. Nothing was left, so the supplier order is gone too.') : $this->back($supplierOrder, 'Removed.');
    }

    /** One step further. Only people with the right to approve make it cost money. */
    public function step(Request $request, SupplierOrder $supplierOrder, string $step): RedirectResponse
    {
        abort_unless(Supply::isOn(), 404);
        Gate::authorize(in_array($step, ['approve', 'reopen', 'send'], true) ? 'shop.supply_approve' : 'shop.purchases');
        $user = $request->user();
        $line = ['nullable', 'string', 'not_regex:/[\x00-\x1F\x7F]/'];
        $data = $request->validate(['expected_on' => ['nullable', 'date_format:Y-m-d'], 'their_number' => [...$line, 'max:80'], 'tracking' => [...$line, 'max:200'], 'why' => [$step === 'refused' ? 'required' : 'nullable', 'string', 'max:300']], ['why.required' => 'Write why.']);
        match ($step) {
            'approve' => $this->orders->approve($supplierOrder, $request->boolean('sure'), $user),
            'reopen' => $this->orders->reopen($supplierOrder, $user),
            'send' => $this->orders->send($supplierOrder, $user),
            'confirm' => $this->orders->confirm($supplierOrder, $data, $user),
            'dispatch' => $this->orders->dispatch($supplierOrder, $data['tracking'] ?? null, $user),
            'arrived' => $this->orders->arrived($supplierOrder, $user),
            'refused' => $this->orders->refused($supplierOrder, $data['why'], $user),
            'cancel' => $this->orders->cancel($supplierOrder, $data['why'] ?? null, $user),
            default => abort(404),
        };

        return $this->back($supplierOrder, ['approve' => 'Approved. Now send it to the supplier.', 'send' => 'Written down as sent.', 'refused' => 'Written down. You can choose another supplier now.',
            'cancel' => 'Cancelled.'.($supplierOrder->sent_at === null ? '' : ' Tell the supplier yourself: this page did not.')][$step] ?? 'Saved.');
    }

    /** The supplier's bill, and whether the owner paid it. No money moves from here. */
    public function invoice(Request $request, SupplierOrder $supplierOrder): RedirectResponse
    {
        $this->mayBuy();
        $request->merge(['invoice' => Money::typed($request->input('invoice'), $supplierOrder->currency)]);
        $data = $request->validate(['invoice_number' => ['nullable', 'string', 'max:80'], 'invoice' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'], 'invoice_on' => ['nullable', 'date_format:Y-m-d'], 'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:tomorrow']],
            ['invoice.*' => 'Write the amount like 4.99.', 'paid_on.*' => 'Write the day you paid, not a later one.']);
        $this->orders->invoice($supplierOrder, ['invoice_number' => $data['invoice_number'] ?? null, 'invoice_minor' => isset($data['invoice']) ? Money::minor($data['invoice']) : null, 'invoice_on' => $data['invoice_on'] ?? null, 'paid_on' => $data['paid_on'] ?? null], $request->user());

        return $this->back($supplierOrder, 'Saved.');
    }

    public function problem(Request $request, SupplierOrder $supplierOrder): RedirectResponse
    {
        $this->mayBuy();
        $what = $request->validate(['problem' => ['required', 'string', 'max:500'], 'solved' => ['nullable', 'boolean']], ['problem.*' => 'Write it in a few words.'])['problem'];
        $request->boolean('solved') ? $this->orders->solved($supplierOrder, $what, $request->user()) : $this->orders->problem($supplierOrder, $what, $request->user());

        return $this->back($supplierOrder, 'Written down.');
    }

    /** What the owner gives the supplier: a page to print, or a table. */
    public function sheet(SupplierOrder $supplierOrder): View
    {
        $this->maySee();
        $o = $supplierOrder->load(['supplier', 'order', 'lines', 'jobs.artwork']);

        return view('admin.shop.supplier-order-sheet', ['o' => $o, 'address' => Supply::address(), 'buyer' => Gate::allows('shop.customers'), 'office' => true]);
    }

    public function csv(SupplierOrder $supplierOrder, SupplierOrderSheet $sheet): StreamedResponse
    {
        $this->maySee();
        $this->audit->record('shop.supplier_order_taken', $supplierOrder);

        return $sheet->csv($supplierOrder->load(['order', 'lines', 'jobs.artwork']), Gate::allows('shop.customers'));
    }

    /** The owner's limits, and where suppliers send to. */
    public function settings(Request $request): RedirectResponse
    {
        abort_unless(Supply::isOn(), 404);
        Gate::authorize('shop.settings');
        $request->merge(['limit' => Money::typedAll((array) $request->input('limit', []))]);
        $data = $request->validate(['limit' => ['nullable', 'array:'.implode(',', array_keys(Money::CURRENCIES))], 'limit.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'], 'address' => ['nullable', 'string', 'max:500']], ['limit.*.*' => 'Write the amount like 100.']);
        Setting::put('shop.supply_limit', array_map(fn ($most) => Money::minor($most), array_filter($data['limit'] ?? [], fn ($most) => $most !== null)), $request->user()->id);
        Setting::put('shop.supply_address', trim(str_replace("\r\n", "\n", (string) ($data['address'] ?? ''))) ?: null, $request->user()->id);
        $this->audit->record('shop.supply_settings_changed');

        return redirect()->route('admin.shop.supplier-orders')->with('message', 'Saved.');
    }

    private function maySee(): void
    {
        abort_unless(Supply::isOn(), 404);
        abort_unless(Gate::any(['shop.purchases', 'shop.supply_approve']), 403);
    }

    private function mayBuy(): void
    {
        abort_unless(Supply::isOn(), 404);
        Gate::authorize('shop.purchases');
    }

    private function back(SupplierOrder $order, string $message): RedirectResponse
    {
        return redirect()->route('admin.shop.supplier-orders.show', $order)->with('message', $message);
    }
}
