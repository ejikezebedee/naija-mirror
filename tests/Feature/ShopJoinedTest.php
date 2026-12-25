<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SuppliesOrders;
use Tests\TestCase;

/** Where payments, suppliers and parcels meet. Each part has its own tests; these are about the places between them. All data is example data. */
class ShopJoinedTest extends TestCase
{
    use RefreshDatabase, SuppliesOrders;

    public function test_a_supplier_never_posts_an_order_the_buyer_collects(): void
    {
        $this->signIn($this->staff(Role::Owner));
        Setting::put('shop.switch.direct_supply', true);
        $supplier = $this->supplier();
        $order = $this->paidOrder(['M' => 1]);
        $order->forceFill(['pickup' => ['name' => 'Example Hall', 'address' => '2 Example Road', 'hours' => null]])->save();
        $this->split($order, [$order->items()->value('id') => [$supplier, 1]])->assertSessionHasNoErrors();
        $made = SupplierOrder::query()->sole();
        $this->get(route('admin.shop.supplier-orders.show', $made))->assertOk()->assertSee('the buyer collects this order');
        $this->costs($made, with: ['ship_to' => 'buyer'])->assertSessionHasErrors('ship_to');
        $made->update(['ship_to' => 'buyer']);
        $this->step($made, 'approve')->assertSessionHasErrors('ship_to');
        $this->assertFalse($made->refresh()->showsBuyer());
    }

    public function test_pieces_that_left_in_a_parcel_are_not_ordered_from_a_supplier_too(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $supplier = $this->supplier();
        $order = $this->paidOrder(['M' => 3]);
        $line = $order->items()->value('id');
        $this->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line => 2], 'do' => 'send', 'form' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(Shipment::SENT, Shipment::query()->sole()->status);
        $this->split($order, [$line => [$supplier, 2]])->assertSessionHasErrors('lines');
        $this->split($order, [$line => [$supplier, 1]])->assertSessionHasNoErrors();
        $this->assertSame(1, (int) SupplierOrderLine::query()->sum('quantity'));
    }

    public function test_what_a_supplier_order_brings_counts_points_and_money_given_back(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $order = $this->paidOrder(['M' => 1]);
        $this->split($order, [$order->items()->value('id') => [$this->supplier(), 1]])->assertSessionHasNoErrors();
        $made = SupplierOrder::query()->sole();
        $made->update(['currency' => $order->currency]);
        $all = $made->refresh()->earned();
        $this->assertSame($order->items_minor, $all);
        $order->forceFill(['points_minor' => intdiv($all, 2)])->save();
        $this->assertSame($all - intdiv($all, 2), $made->refresh()->load('order')->earned());
    }

    public function test_the_tracking_number_a_supplier_wrote_goes_with_the_address(): void
    {
        $this->signIn($this->staff(Role::Owner));
        $order = $this->paidOrder(['M' => 1]);
        $this->split($order, [$order->items()->value('id') => [$this->supplier(), 1]])->assertSessionHasNoErrors();
        $made = SupplierOrder::query()->sole();
        $made->update(['tracking' => 'EXAMPLE-TRACK-1']);
        \App\Models\SupplyEvent::query()->create(['supplier_order_id' => $made->id, 'event' => 'dispatched', 'note' => 'EXAMPLE-TRACK-1']);
        \App\Models\SupplyEvent::query()->create(['supplier_order_id' => $made->id, 'event' => 'confirmed', 'note' => 'Expected 1 Jan 2027']);
        $order->forceFill(['paid_at' => now()->subMonthsNoOverflow(12)])->save();
        app(\App\Services\Shop\ShopCheckout::class)->prune();
        $this->assertSame('EXAMPLE-TRACK-1', $made->refresh()->tracking);
        $order->forceFill(['paid_at' => now()->subMonthsNoOverflow(13)->subDay()])->save();
        app(\App\Services\Shop\ShopCheckout::class)->prune();
        $this->assertNull($made->refresh()->tracking);
        $this->assertSame([null, 'Expected 1 Jan 2027'], \App\Models\SupplyEvent::query()->whereIn('event', ['dispatched', 'confirmed'])->orderBy('id')->pluck('note')->all());
    }
}
