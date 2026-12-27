<?php

namespace Tests\Feature\Scenarios;

use App\Enums\Role;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Mail\ShopRefunded;
use App\Models\ProductionJob;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\SupplierOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\PlaysShop;
use Tests\Support\PlaysSuppliers;
use Tests\TestCase;

/** Section 41, making and sending: suppliers, the workshop and carriers let the shop down. SIMULATION: see Tests\Support\PlaysShop. */
class ShopScenarioSupplyTest extends TestCase
{
    use PlaysShop, PlaysSuppliers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->opensShop();
    }

    public function test_e2e_010_a_supplier_has_no_more_and_another_one_steps_in(): void
    {
        [$first, $second] = [$this->supplier('First Example'), $this->supplier('Second Example')];
        $manager = $this->person(Role::StoreManager);
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M', 2);
        $this->pays($order);
        $line = $order->items()->sole()->id;

        $this->chooses($order, [$line => [$first, 2]])->assertSessionHasNoErrors();
        $asked = $this->sendsTo($first);
        $this->hour();
        $this->assertSame([800000, -850000], [$this->books()['goods'], $this->books()['payable']]);
        $this->chooses($order, [$line => [$second, 1]])->assertSessionHasErrors('lines');
        $this->maker($first)->get(route('admin.supply.show', $asked->id))->assertOk()->assertSee('Example shirt')->assertDontSee('ada@example.com');
        $this->answers($asked, 'refused', ['why' => 'Size M is sold out'])->assertSessionHasNoErrors();
        $this->assertSame(1, $manager->notifications()->count());
        $this->office()->get(route('admin.shop.supplier-orders.show', $asked))->assertOk()->assertSee('Size M is sold out');

        // The pieces are free again, and the second supplier gets the order. Nothing of the first one is owed.
        $this->chooses($order, [$line => [$second, 2]])->assertSessionHasNoErrors();
        $made = $this->sendsTo($second, '4500');
        $this->answers($made, 'confirm', ['expected_on' => now()->addDays(2)->toDateString()])->assertSessionHasNoErrors();
        $this->answers($made, 'dispatch', ['tracking' => 'TR-9'])->assertSessionHasNoErrors();
        $this->steps($made, 'arrived')->assertSessionHasNoErrors();
        $this->answers($asked, 'confirm')->assertNotFound();
        $this->packs($order, [$line => 2])->assertSessionHasNoErrors();
        $this->hour();
        $this->night();

        $this->assertSame(['refused', 'arrived'], [$asked->refresh()->status, $made->refresh()->status]);
        $this->assertSame([900000, -950000, 50000], [$this->books()['goods'], $this->books()['payable'], $this->books()['supplier_delivery']]);
        $this->assertSame([3, 'sent', ['invoice']], [$this->left($shirt), $order->refresh()->shipping_state, $this->papers($order)]);
        // The buyer never hears of it.
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee('First Example')->assertDontSee('Second Example')->assertDontSee('sold out');
        $this->assertMails(1, ShopOrderSent::class, 'ada@example.com');
        $this->assertMails(1, ShopReceipt::class);
    }

    /**
     * The shop has no real connection to a supplier yet, so no real breakdown can be played. What is there already is the place
     * where one will be: a supplier whose connection cannot send. No form lets anybody choose it, so it is set by hand here.
     */
    public function test_e2e_011_the_connection_to_a_supplier_does_not_work(): void
    {
        $supplier = $this->supplier('First Example');
        $this->put(route('admin.shop.suppliers.update', $supplier), ['name' => 'First Example', 'channel' => 'print_company'])->assertSessionHasErrors('channel');
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M');
        $this->pays($order);
        $line = $order->items()->sole()->id;
        $supplier->update(['channel' => 'print_company']);

        $this->chooses($order, [$line => [$supplier, 1]])->assertSessionHasNoErrors();
        $asked = $this->agrees($supplier);
        foreach ([1, 2] as $time) {
            $this->steps($asked, 'send')->assertSessionHasErrors('channel');
        }
        $this->assertSame(['approved', null, 0], [$asked->refresh()->status, $asked->sent_at, $asked->events()->where('event', 'sent')->count()]);
        $this->hour();
        $this->assertArrayNotHasKey('payable', $this->books(), 'nothing is owed for what was never sent');
        $this->maker($supplier)->get(route('admin.supply'))->assertOk()->assertDontSee($asked->number());
        $this->maker($supplier)->get(route('admin.supply.show', $asked->id))->assertNotFound();

        // The office does it by hand. The same order goes out, once.
        $this->office()->put(route('admin.shop.suppliers.update', $supplier), ['name' => 'First Example', 'channel' => 'hand'])->assertSessionHasNoErrors();
        $this->steps($asked, 'send')->assertSessionHasNoErrors();
        $this->steps($asked, 'send')->assertConflict();
        $this->hour();
        $this->assertSame([1, 1, -450000], [SupplierOrder::query()->count(), $asked->events()->where('event', 'sent')->count(), $this->books()['payable']]);
        $this->maker($supplier)->get(route('admin.supply.show', $asked->id))->assertOk();
        $this->assertSame(['paid', 4], [$order->refresh()->status, $this->left($shirt)]);
    }

    public function test_e2e_012_a_design_fails_its_check(): void
    {
        $shirt = $this->sellsShirt();
        $this->opensStudio($shirt);
        // A small photo, drawn so large that it would look blurred.
        $photo = $this->buyer()->post('/studio/files', ['rights' => '1', 'file' => UploadedFile::fake()->image('logo.png', 200, 200)], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $content = fn (int $size) => ['sides' => ['front' => [['id' => 'b', 'type' => 'image', 'x' => 30, 'y' => 40, 'w' => $size, 'h' => $size, 'file' => $photo]]]];
        $design = $this->postJson('/studio/designs', ['product' => $shirt->slug, 'name' => 'My photo', 'content' => $content(50)])->assertCreated()->json('id');
        $this->assertStringContainsString('resolution', (string) json_encode($this->getJson('/studio/designs/'.$design)->assertOk()->json('problems')));
        $this->postJson("/studio/designs/{$design}/approve", ['revision' => 1, 'rights' => true])->assertUnprocessable();
        $this->assertSame(0, \App\Models\OrderArtwork::query()->count());
        $this->get('/cart')->assertSee('Your cart is empty');

        // Smaller it is sharp, so it can be approved and bought.
        $this->putJson('/studio/designs/'.$design, ['revision' => 1, 'content' => $content(25)])->assertOk()->assertJsonPath('problems', []);
        $artwork = $this->postJson("/studio/designs/{$design}/approve", ['revision' => 2, 'rights' => true])->assertCreated()->json('artwork');
        $this->puts($shirt, 'M', 2, ['artwork' => $artwork])->assertSessionHasNoErrors();
        $this->orders()->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->pays($order);
        $line = $order->items()->sole();

        // The check after printing finds one bad shirt. Only that one is made again.
        $this->office(Role::ProductionManager)->post(route('admin.shop.order.production', $order), ['items' => [$line->id]])->assertSessionHasNoErrors();
        $job = ProductionJob::query()->sole();
        $this->get(route('admin.shop.production.file', [$job, 'front', 'png']))->assertOk();
        $this->job($job, 'making')->assertSessionHasNoErrors();
        $this->job($job, 'made')->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.check', $job), ['good' => 1, 'bad' => 1])->assertSessionHasErrors('note');
        $this->post(route('admin.shop.production.check', $job), ['good' => 1, 'bad' => 1, 'note' => 'The print is crooked'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.again', $job), ['quantity' => 2, 'reason' => 'Crooked'])->assertSessionHasErrors('quantity');
        $this->post(route('admin.shop.production.again', $job), ['quantity' => 1, 'reason' => 'Crooked'])->assertSessionHasNoErrors();
        $again = ProductionJob::query()->latest('id')->firstOrFail();
        $this->job($again, 'made')->assertSessionHasNoErrors();
        $this->post(route('admin.shop.production.check', $again), ['good' => 1, 'bad' => 0])->assertSessionHasNoErrors();
        $this->assertSame([1, 1, 1, $line->artwork_id], [$job->refresh()->good, $job->bad, $again->refresh()->good, $again->artwork_id]);

        $this->packs($order, [$line->id => 2])->assertSessionHasNoErrors();
        $this->hour();
        $this->assertSame(['paid', 'sent', 3, 2200000, ['invoice']], [$order->refresh()->status, $order->shipping_state, $this->left($shirt), $order->amount_minor, $this->papers($order)]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee('crooked');
        $this->assertMails(1, ShopOrderSent::class, 'ada@example.com');
    }

    public function test_e2e_026_two_suppliers_make_one_order(): void
    {
        [$first, $second] = [$this->supplier('First Example'), $this->supplier('Second Example')];
        $shirt = $this->sellsShirt();
        $this->buyer()->puts($shirt, 'M', 2)->assertSessionHasNoErrors();
        $order = $this->buysNow($shirt, 'L');
        $this->pays($order);
        [$m, $l] = [$order->items()->where('option', 'M')->sole()->id, $order->items()->where('option', 'L')->sole()->id];
        $this->chooses($order, [$m => [$first, 3], $l => [$second, 1]])->assertSessionHasErrors('lines');
        $this->chooses($order, [$m => [$first, 2], $l => [$second, 1]])->assertSessionHasNoErrors();
        [$a, $b] = [$this->sendsTo($first), $this->sendsTo($second, '5000', '0')];

        // Each sees only their own part, and no buyer.
        $this->maker($first)->get(route('admin.supply.show', $a->id))->assertOk()->assertDontSee('Ada Obi');
        $this->get(route('admin.supply.show', $b->id))->assertNotFound();
        $this->answers($a, 'dispatch', ['tracking' => 'A-1'])->assertSessionHasNoErrors();
        $this->steps($a, 'arrived')->assertSessionHasNoErrors();
        $this->packs($order, [$m => 2], ['carrier_name' => 'Example Post', 'tracking' => 'P-1', 'cost' => '700', 'cost_currency' => 'NGN'])->assertSessionHasNoErrors();
        $this->assertSame([true, 'part'], [$order->refresh()->toSend(), $order->shipping_state]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('P-1');

        $this->travel(1)->days();
        $this->answers($b, 'dispatch')->assertSessionHasNoErrors();
        $this->steps($b, 'arrived')->assertSessionHasNoErrors();
        $this->packs($order, [$m => 1])->assertStatus(302)->assertSessionHasErrors();
        $this->packs($order, [$l => 1], ['carrier_name' => 'Example Post', 'tracking' => 'P-2', 'cost' => '700', 'cost_currency' => 'NGN'])->assertSessionHasNoErrors();
        $this->hour();
        $this->night();

        $this->assertSame([false, 'sent', 2], [$order->refresh()->toSend(), $order->shipping_state, $order->shipments()->count()]);
        $this->assertSame([3, 4, ['invoice']], [$this->left($shirt), $this->left($shirt, 'L'), $this->papers($order)]);
        $books = $this->books();
        $this->assertSame([2885500, -2700000, 1300000, 50000, -1350000, 140000], [$books['paystack'], $books['sales'], $books['goods'], $books['supplier_delivery'], $books['payable'], $books['delivery_cost']]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('P-1')->assertSee('P-2');
        $this->assertMails(2, ShopOrderSent::class, 'ada@example.com');
        $this->assertMails(1, ShopReceipt::class);
    }

    public function test_e2e_029_the_maker_says_no_and_the_buyer_gets_the_money_back(): void
    {
        $maker = $this->supplier('Example Printers');
        $shirt = $this->sellsShirt();
        $this->opensStudio($shirt);
        $this->buyer()->puts($shirt, 'M', 1, ['artwork' => $this->approves($this->draws($shirt))])->assertSessionHasNoErrors();
        $this->orders()->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->pays($order);
        $line = $order->items()->sole()->id;
        $this->chooses($order, [$line => [$maker, 1]])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.production', $order), ['items' => [$line]])->assertSessionHasNoErrors();
        $asked = $this->sendsTo($maker);
        $job = ProductionJob::query()->sole();
        $this->maker($maker)->get(route('admin.supply.file', [$asked->id, $job->id, 'front', 'png']))->assertOk();
        $this->answers($asked, 'refused')->assertSessionHasErrors('why');
        $this->answers($asked, 'refused', ['why' => 'Our machine is broken'])->assertSessionHasNoErrors();
        $this->assertSame(['refused', 'cancelled'], [$asked->refresh()->status, $job->refresh()->status]);
        $this->maker($maker)->get(route('admin.supply.file', [$asked->id, $job->id, 'front', 'png']))->assertNotFound();

        // Nobody else can print it, so the office gives the money back.
        $refund = $this->refunds($order, null, ['put_back' => '1']);
        $this->chooses($order, [$line => [$maker, 1]])->assertSessionHasErrors('lines');
        $this->hour();
        $this->night();
        $this->assertSame(['done', 1200000, 'refunded'], [$refund->state, $refund->amount_minor, $order->refresh()->status]);
        $this->assertSame(4, $this->left($shirt), 'a shirt with the design of a buyer is never put back by itself; the office counts the blank one again');
        $this->assertSame(['invoice', 'cancellation'], $this->papers($order));
        $books = $this->books();
        $this->assertSame([-14500, 1200000, false, false], [$books['paystack'], $books['refunds'], isset($books['payable']), isset($books['goods'])]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee('Our machine is broken');
        $this->assertMails(1, ShopRefunded::class, 'ada@example.com');
        $this->assertMails(0, ShopOrderSent::class);
    }

    /** No carrier is connected: a person takes the parcel there and types the number. So the breakdown is a carrier who does not take it. */
    public function test_e2e_035_the_carrier_does_not_take_the_parcel_and_another_one_does(): void
    {
        $shirt = $this->sellsShirt();
        $order = $this->buyer()->buysNow($shirt, 'M');
        $this->pays($order);
        $line = $order->items()->sole()->id;
        $this->packs($order, [$line => 1], ['do' => 'prepare', 'carrier_name' => 'First Example Post'])->assertSessionHasNoErrors();
        $parcel = Shipment::query()->sole();
        $this->night();
        $this->assertSame([null, true, 0], [$parcel->refresh()->sent_at, $order->refresh()->toSend(), count(\Illuminate\Support\Facades\Mail::sent(ShopOrderSent::class))]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee('First Example Post');
        $this->office(Role::WarehouseManager)->get(route('admin.shop.orders'))->assertOk()->assertSee($order->number());
        // It is in a parcel already, so nobody packs it a second time.
        $this->packs($order, [$line => 1])->assertSessionHasErrors();

        $sent = ['status' => 'sent', 'carrier_name' => 'Second Example Post', 'tracking' => 'S-22', 'weight' => '0.4', 'cost' => '1500', 'cost_currency' => 'NGN'];
        $this->office()->post(route('admin.shop.parcel.status', $parcel), $sent)->assertSessionHasNoErrors();
        $this->post(route('admin.shop.parcel.status', $parcel), $sent)->assertConflict();
        $this->hour();
        $this->assertSame(['sent', 4, 1, 150000], [$order->refresh()->shipping_state, $this->left($shirt), Shipment::query()->count(), $this->books()['delivery_cost']]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('Second Example Post')->assertSee('S-22')->assertDontSee('First Example Post');
        $this->assertMails(1, ShopOrderSent::class, 'ada@example.com');
        $this->office()->post(route('admin.shop.parcel.status', $parcel), ['status' => 'delivered'])->assertSessionHasNoErrors();
        $this->assertSame('delivered', $parcel->refresh()->status);
    }
}
