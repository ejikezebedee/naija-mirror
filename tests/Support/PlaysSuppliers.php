<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Models\ProductionJob;
use App\Models\ShopOrder;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** SIMULATION. Suppliers with a person who has the suppliers' own page, and the steps of the office for them. Used with PlaysShop. */
trait PlaysSuppliers
{
    /** @var array<int, User> by supplier */
    private array $makers = [];

    protected function supplier(string $name): Supplier
    {
        $this->office()->post(route('admin.shop.suppliers.store'), ['name' => $name])->assertSessionHasNoErrors();
        $supplier = Supplier::query()->where('name', $name)->sole();
        $this->makers[$supplier->id] = $this->staff(Role::Supplier);
        $this->post(route('admin.shop.suppliers.people.store', $supplier), ['user' => $this->makers[$supplier->id]->id])->assertSessionHasNoErrors();

        return $supplier;
    }

    /** The supplier's own person, in their own browser. */
    protected function maker(Supplier $supplier): static
    {
        return $this->turn('supplier '.$supplier->id)->signIn($this->makers[$supplier->id]);
    }

    /** @param  array<int, array{0: Supplier, 1: int}>  $lines  by order line */
    protected function chooses(ShopOrder $order, array $lines): TestResponse
    {
        return $this->office()->from(route('admin.shop.order.supply', $order))->post(route('admin.shop.order.split', $order), ['form' => (string) Str::uuid(), 'lines' => array_map(fn (array $l) => ['supplier' => $l[0]->id, 'quantity' => $l[1]], $lines)]);
    }

    /** The office writes what a piece costs, agrees to it, and sends it. */
    protected function sendsTo(Supplier $supplier, string $each = '4000', string $delivery = '500'): SupplierOrder
    {
        $order = $this->agrees($supplier, $each, $delivery);
        $this->steps($order, 'send')->assertSessionHasNoErrors();

        return $order->refresh();
    }

    protected function agrees(Supplier $supplier, string $each = '4000', string $delivery = '500'): SupplierOrder
    {
        $order = SupplierOrder::query()->where('supplier_id', $supplier->id)->where('status', 'draft')->sole();
        $this->office()->put(route('admin.shop.supplier-orders.update', $order), ['currency' => 'NGN', 'delivery' => $delivery, 'ship_to' => 'shop', 'unit' => $order->lines()->pluck('id')->mapWithKeys(fn ($id) => [$id => $each])->all()])->assertSessionHasNoErrors();
        $this->steps($order, 'approve')->assertSessionHasNoErrors();

        return $order->refresh();
    }

    protected function steps(SupplierOrder $order, string $step, array $with = []): TestResponse
    {
        return $this->office()->from(route('admin.shop.supplier-orders.show', $order))->post(route('admin.shop.supplier-orders.step', [$order, $step]), $with);
    }

    /** One of the steps on the supplier's own page. */
    protected function answers(SupplierOrder $order, string $step, array $with = []): TestResponse
    {
        return $this->maker($order->supplier)->from(route('admin.supply'))->post(route('admin.supply.step', [$order->id, $step]), $with);
    }

    protected function job(ProductionJob $job, string $step, array $with = []): TestResponse
    {
        return $this->office()->from(route('admin.shop.production.show', $job))->post(route('admin.shop.production.step', [$job, $step]), $with);
    }

    /** @param  array<int, int>  $pieces  by order line */
    protected function packs(ShopOrder $order, array $pieces, array $with = []): TestResponse
    {
        return $this->office()->from(route('admin.shop.order', $order))->post(route('admin.shop.parcel.store', $order), $with + ['pieces' => $pieces, 'do' => 'send', 'form' => (string) Str::uuid()]);
    }
}
