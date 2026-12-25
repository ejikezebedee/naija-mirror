<?php

namespace App\Services\Shop\Suppliers;

use App\Models\ProductionJob;
use App\Models\SupplierOrder;
use App\Services\NewsroomNotifier;

/** Tells the office once when a day somebody wrote down has passed: a supplier's promise, or the day a job must be ready. */
final class LateWork
{
    public function __construct(private readonly NewsroomNotifier $notifier) {}

    public function tell(): int
    {
        if (! Supply::isOn()) {
            return 0;
        }
        $orders = SupplierOrder::query()->late()->whereNull('late_told_at')->with('supplier')->get();
        foreach ($orders as $order) {
            $this->notifier->toAbility('shop.purchases', 'supply', $order->number().' from '.$order->supplier->name.' is late. It was expected on '.$order->expected_on?->format('j F Y').'.', route('admin.shop.supplier-orders.show', $order));
            $order->update(['late_told_at' => now()]);
        }
        $jobs = ProductionJob::query()->late()->whereNull('late_told_at')->get();
        foreach ($jobs as $job) {
            $this->notifier->toAbility('shop.production', 'supply', $job->number().', '.$job->label().', is late. It had to be ready on '.$job->due_on?->format('j F Y').'.', route('admin.shop.production.show', $job));
            $job->update(['late_told_at' => now()]);
        }

        return $orders->count() + $jobs->count();
    }
}
