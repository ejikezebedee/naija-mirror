<?php

namespace Tests\Support;

use App\Models\Product;
use App\Models\ProductionJob;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Services\Shop\ShopCheckout;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Example suppliers, products and paid orders. SIMULATION: payments are the practice ones. */
trait SuppliesOrders
{
    protected Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        config(['membership.gateway' => 'practice']);
        $this->shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'colour' => 'White', 'price_minor' => 2000, 'currency' => 'USD', 'options' => ['M' => 50, 'L' => 50], 'published' => true]);
    }

    protected function supplier(string $name = 'Example Supplier', array $with = []): Supplier
    {
        return Supplier::query()->create($with + ['name' => $name]);
    }

    /** @param  array<string, int>  $sizes */
    protected function paidOrder(array $sizes = ['M' => 3], array $with = []): ShopOrder
    {
        $sum = array_sum($sizes) * 2000;
        $order = ShopOrder::query()->create($with + ['uuid' => (string) Str::uuid(), 'fingerprint' => Str::random(64), 'status' => 'paid', 'currency' => 'USD', 'items_minor' => $sum, 'amount_minor' => $sum, 'email' => 'buyer@example.com', 'email_hash' => str_repeat('a', 64),
            'delivery' => ['name' => 'Ada Example', 'street' => '1 Test Road', 'postcode' => '', 'city' => 'Lagos', 'region' => '', 'country' => 'NG', 'phone' => '0800555'], 'needs_delivery' => true, 'provider' => 'practice', 'paid_at' => now()]);
        foreach ($sizes as $size => $quantity) {
            $order->items()->create(['product_id' => $this->shirt->id, 'name' => 'Example shirt', 'option' => $size, 'sku' => 'EX-'.$size, 'quantity' => $quantity, 'unit_minor' => 2000]);
        }

        return $order;
    }

    /** @param  array<int, array{0: Supplier, 1: int}>  $lines  by item */
    protected function split(ShopOrder $order, array $lines, ?string $form = null): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('admin.shop.order.supply', $order))->post(route('admin.shop.order.split', $order), ['form' => $form ?? (string) Str::uuid(), 'lines' => array_map(fn ($l) => ['supplier' => $l[0]->id, 'quantity' => $l[1]], $lines)]);
    }

    protected function costs(SupplierOrder $order, string $each = '5', string $delivery = '0', array $with = []): \Illuminate\Testing\TestResponse
    {
        return $this->from('/admin')->put(route('admin.shop.supplier-orders.update', $order), $with + ['currency' => 'USD', 'delivery' => $delivery, 'ship_to' => 'shop', 'unit' => $order->lines()->pluck('id')->mapWithKeys(fn ($id) => [$id => $each])->all()]);
    }

    protected function step(SupplierOrder $order, string $step, array $with = []): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('admin.shop.supplier-orders.show', $order))->post(route('admin.shop.supplier-orders.step', [$order, $step]), $with);
    }

    /** One paid order whose pieces are all at the supplier. */
    protected function sent(Supplier $supplier, array $with = [], ?ShopOrder $order = null): SupplierOrder
    {
        $order ??= $this->paidOrder();
        $this->split($order, $order->items->mapWithKeys(fn ($i) => [$i->id => [$supplier, $i->quantity]])->all())->assertSessionHasNoErrors();
        $made = SupplierOrder::query()->latest('id')->firstOrFail();
        $this->costs($made, with: $with)->assertSessionHasNoErrors();
        $this->step($made, 'approve')->assertSessionHasNoErrors();
        $this->step($made, 'send')->assertSessionHasNoErrors();

        return $made->refresh();
    }

    /** A paid order with a customer's own design. */
    protected function designed(int $quantity = 1): ShopOrder
    {
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['USD' => 200], 'abroad' => ['USD' => 2500]]);
        $this->shirt->update(['studio' => ['areas' => ['front' => ['w' => 60, 'h' => 80, 'safe' => 2], 'back' => ['w' => 60, 'h' => 80, 'safe' => 2]], 'min_dpi' => 150, 'min_text' => 2, 'min_line' => 0.2, 'shirt' => '#ffffff', 'extra' => ['USD' => 500]]]);
        $text = ['id' => 'a', 'type' => 'text', 'x' => 30, 'y' => 40, 'text' => 'Naija', 'font' => 'serif', 'size' => 8, 'colour' => '#0a5a28'];
        $id = $this->postJson('/studio/designs', ['product' => 'example-shirt', 'name' => 'Mine', 'content' => ['sides' => ['front' => [$text]]]])->assertCreated()->json('id');
        $artwork = $this->postJson("/studio/designs/{$id}/approve", ['revision' => 1, 'rights' => true])->assertCreated()->json('artwork');
        $this->from('/cart')->post(route('shop.cart.add'), ['product' => $this->shirt->id, 'option' => 'M', 'artwork' => $artwork, 'quantity' => $quantity])->assertSessionHasNoErrors();
        $this->from('/cart')->post(route('shop.checkout'), ['currency' => 'USD', 'email' => 'buyer@example.com', 'name' => 'Ada Example', 'street' => '1 Test Road', 'city' => 'Lagos', 'country' => 'NG', 'phone' => '0800555'])->assertSessionHasNoErrors();
        $order = ShopOrder::query()->latest('id')->firstOrFail();
        app(ShopCheckout::class)->markPaid($order, 'practice');

        return $order->refresh();
    }

    protected function jobs(ShopOrder $order): ProductionJob
    {
        $this->post(route('admin.shop.order.production', $order), ['items' => $order->items()->pluck('id')->all()])->assertSessionHasNoErrors();

        return ProductionJob::query()->latest('id')->firstOrFail();
    }
}
