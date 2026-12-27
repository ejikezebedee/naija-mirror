<?php

namespace App\Http\Controllers\Admin;

use App\Models\ProductionJob;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Services\NewsroomNotifier;
use App\Services\Shop\Suppliers\Production;
use App\Services\Shop\Suppliers\SupplierOrders;
use App\Services\Shop\Suppliers\SupplierOrderSheet;
use App\Services\Shop\Suppliers\Supply;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What a supplier's own people see: only orders sent to their supplier. Never a buyer's email address, what a buyer paid,
 * another supplier, or an order that is not sent yet. Everything is looked up through their supplier.
 */
final class SupplyPortalController
{
    public function __construct(private readonly SupplierOrders $orders, private readonly Production $production, private readonly NewsroomNotifier $notifier) {}

    public function index(Request $request): View
    {
        $supplier = $this->supplier($request, false);

        return view('admin.shop.portal', ['supplier' => $supplier, 'orders' => $supplier === null ? null : $this->theirs($supplier)->with(['lines', 'order'])->orderByDesc('id')->paginate(50)]);
    }

    public function show(Request $request, int $id): View
    {
        $o = $this->find($request, $id)->load(['supplier', 'order', 'lines', 'jobs.artwork']);

        return view('admin.shop.supplier-order-sheet', ['o' => $o, 'address' => Supply::address(), 'buyer' => true, 'office' => false]);
    }

    public function csv(Request $request, int $id, SupplierOrderSheet $sheet): StreamedResponse
    {
        return $sheet->csv($this->find($request, $id)->load(['order', 'lines', 'jobs.artwork']), true);
    }

    public function step(Request $request, int $id, string $step): RedirectResponse
    {
        $order = $this->find($request, $id);
        $line = ['nullable', 'string', 'not_regex:/[\x00-\x1F\x7F]/'];
        $data = $request->validate(['expected_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'], 'their_number' => [...$line, 'max:80'], 'tracking' => [...$line, 'max:200'], 'why' => [$step === 'refused' ? 'required' : 'nullable', 'string', 'max:300']],
            ['why.required' => 'Write why.', 'expected_on.*' => 'Choose today or a later day.']);
        match ($step) {
            'confirm' => $this->orders->confirm($order, $data, $request->user()),
            'dispatch' => $this->orders->dispatch($order, $data['tracking'] ?? null, $request->user()),
            'refused' => $this->orders->refused($order, $data['why'], $request->user()),
            default => abort(404),
        };
        $this->notifier->toAbility('shop.purchases', 'supply', $order->supplier->name.', '.$order->number().': '.SupplierOrder::STATUSES[$order->status].'.', route('admin.shop.supplier-orders.show', $order));

        // A refused order leaves their list.
        return ($step === 'refused' ? redirect()->route('admin.supply') : redirect()->route('admin.supply.show', $order->id))->with('message', 'Thank you. The shop was told.');
    }

    public function job(Request $request, int $id, int $job, string $step): RedirectResponse
    {
        $order = $this->find($request, $id);
        $this->production->move($this->jobOf($order, $job), $step, null, $request->user());

        return redirect()->route('admin.supply.show', $order->id)->with('message', 'Saved.');
    }

    public function file(Request $request, int $id, int $job, string $side, string $type): BinaryFileResponse
    {
        return ProductionController::give($this->jobOf($this->find($request, $id), $job), $side, $type);
    }

    private function jobOf(SupplierOrder $order, int $job): ProductionJob
    {
        return $order->jobs()->where('supplier_id', $order->supplier_id)->where('status', '!=', 'cancelled')->findOrFail($job);
    }

    private function find(Request $request, int $id): SupplierOrder
    {
        return $this->theirs($this->supplier($request) ?? abort(403))->findOrFail($id);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<SupplierOrder> */
    private function theirs(Supplier $supplier): \Illuminate\Database\Eloquent\Builder
    {
        return SupplierOrder::query()->where('supplier_id', $supplier->id)->whereIn('status', SupplierOrder::SHOWN);
    }

    private function supplier(Request $request, bool $needed = true): ?Supplier
    {
        Gate::authorize('shop.supplier');
        $supplier = Supply::isOn() ? Supply::supplierOf($request->user()) : null;
        abort_if($needed && $supplier === null, 403);

        return $supplier;
    }
}
