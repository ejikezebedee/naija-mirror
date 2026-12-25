<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopOrderSent;
use App\Models\Product;
use App\Models\ProductParcel;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Services\Shop\Shipping\Carriers;
use App\Services\Shop\Shipping\Tracking;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Stock;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Commerce milestones 11 and 13: packing and sending an order, in one parcel or more, and what happens to each. All data here is example data. */
class ShopParcelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function shirt(array $with = []): Product
    {
        $shirt = Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 10, 'L' => 10], 'published' => true]);
        DB::transaction(fn () => app(Stock::class)->record($shirt, 'opening'));

        return $shirt;
    }

    /** @param  array<string, int>  $sizes  size => pieces; a paid order */
    private function order(Product $shirt, array $sizes, array $with = []): ShopOrder
    {
        $order = ShopOrder::query()->forceCreate($with + ['uuid' => (string) \Str::uuid(), 'provider' => 'paystack', 'email_hash' => str_repeat('a', 64), 'email' => 'ada@example.com', 'currency' => 'NGN', 'amount_minor' => 1200000, 'items_minor' => 1000000, 'delivery_minor' => 200000,
            'needs_delivery' => true, 'delivery' => ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800']]);
        foreach ($sizes as $size => $many) {
            $order->items()->create(['product_id' => $shirt->id, 'name' => $shirt->name, 'option' => $size, 'quantity' => $many, 'unit_minor' => 1000000]);
        }
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    /** @param  array<int, int>  $pieces  by order line */
    private function send(ShopOrder $order, array $pieces, array $with = []): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.parcel.store', $order), $with + ['pieces' => $pieces, 'do' => 'send', 'form' => (string) \Str::uuid()]);
    }

    private function mark(Shipment $parcel, string $status, array $with = []): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.parcel.status', $parcel), ['status' => $status] + $with);
    }

    public function test_an_order_goes_out_in_two_parcels_and_the_buyer_reads_what_is_in_each(): void
    {
        Setting::put('shop.carriers', [['id' => 'own1', 'name' => 'Example Couriers', 'pattern' => 'https://track.example.com/?n={number}']]);
        $order = $this->order($this->shirt(), ['M' => 2, 'L' => 1]);
        [$m, $l] = $order->items()->orderBy('id')->pluck('id')->all();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertOk()->assertSee('Send the parcel')->assertSee('Example Couriers');
        $this->send($order, [$m => 2, $l => 0], ['carrier_name' => 'example couriers', 'tracking' => 'AB 12/3'])->assertSessionHasNoErrors()->assertSessionHas('message', 'Sent. We emailed the buyer.');
        $order->refresh();
        $this->assertSame([null, 'part', 'Partly sent'], [$order->sent_at, $order->shipping_state, $order->statusLabel()]);
        Mail::assertSent(ShopOrderSent::class, function (ShopOrderSent $mail) {
            $text = $mail->render();

            return $mail->hasTo('ada@example.com') && str_contains($text, 'Example shirt, M × 2') && ! str_contains($text, 'Example shirt, L') && str_contains($text, 'https://track.example.com/?n=AB%2012%2F3') && str_contains($text, 'rest') && str_contains($text, 'Example Couriers');
        });
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('https://track.example.com/?n=AB%2012%2F3', false)->assertSee('rel="noopener noreferrer nofollow"', false)->assertSee('The rest follows');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.orders', ['show' => 'to-send']))->assertSee($order->number());

        $this->send($order, [$m => 0, $l => 1])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertNotNull($order->sent_at);
        $this->assertSame(['sent', 'Sent', false], [$order->shipping_state, $order->statusLabel(), $order->toSend()]);
        Mail::assertSent(ShopOrderSent::class, 2);
        $this->assertSame([1, 2], $order->shipments()->pluck('number')->all());
        $this->assertSame(['M' => 8, 'L' => 9], $order->items()->first()->product->options);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.parcel_sent']);
    }

    public function test_never_more_pieces_than_were_bought_and_never_an_empty_parcel(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 2]);
        $other = $this->order($shirt, ['M' => 5]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 3])->assertSessionHasErrors('pieces');
        $this->send($order, [$line => 0])->assertSessionHasErrors('pieces');
        $this->send($order, [$line => -1])->assertSessionHasErrors();
        $this->send($order, [$other->items()->sole()->id => 1])->assertSessionHasErrors('pieces');
        $this->send($order, [$line => 1])->assertSessionHasNoErrors();
        $this->send($order, [$line => 2])->assertSessionHasErrors('pieces');
        $this->assertSame(1, Shipment::query()->count());
        app(ShopCheckout::class)->markRefunded($other, null);
        $this->send($other, [$other->items()->sole()->id => 1])->assertStatus(409);
    }

    public function test_a_parcel_is_prepared_with_its_papers_before_it_is_sent(): void
    {
        Setting::put('shop.sender', "Example Shop\n9 Example Close\nEnugu");
        $order = $this->order($this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 2], ['do' => 'prepare', 'weight' => '0,75'])->assertSessionHasNoErrors();
        $parcel = Shipment::query()->sole();
        $this->assertSame(['packing', 750, null], [$parcel->status, $parcel->weight_grams, $order->refresh()->sent_at]);
        Mail::assertNotSent(ShopOrderSent::class);
        $this->get('/shop/order/'.$order->uuid)->assertDontSee('Parcel 1');
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop.parcel.paper', [$parcel, 'packing']))->assertOk()->assertSee('Packing list')->assertSee('Example shirt, M')->assertSee('1 Example Street')->assertDontSee('₦');
        $this->signIn($owner)->get(route('admin.shop.parcel.paper', [$parcel, 'label']))->assertOk()->assertSee('Ada Obi')->assertSee('9 Example Close')->assertSee('+234 800')->assertSee('0.75 kg');
        $this->signIn($owner)->get(route('admin.shop.parcel.paper', [$parcel, 'return']))->assertOk()->assertSee('9 Example Close');
        $this->signIn($this->staff('production_manager'))->get(route('admin.shop.parcel.paper', [$parcel, 'packing']))->assertOk()->assertSee('Example shirt, M')->assertDontSee('1 Example Street');
        $this->signIn($this->staff('production_manager'))->get(route('admin.shop.parcel.paper', [$parcel, 'label']))->assertForbidden();
        $this->signIn($this->staff(Role::Author))->get(route('admin.shop.parcel.paper', [$parcel, 'packing']))->assertForbidden();
        $this->signIn($this->staff('customer_support'))->post(route('admin.shop.parcel.status', $parcel), ['status' => 'sent'])->assertForbidden();
        $this->signIn($this->staff('customer_support'))->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line => 1], 'do' => 'send'])->assertForbidden();

        $this->mark($parcel, 'sent', ['carrier_name' => 'Example Post', 'tracking' => 'XY1'])->assertSessionHasNoErrors();
        $this->assertSame(['sent', 'Example Post', 'XY1', null], [$parcel->refresh()->status, $parcel->carrier_name, $parcel->tracking, $parcel->tracking_url]);
        Mail::assertSent(ShopOrderSent::class, 1);
        $this->mark($parcel, 'sent')->assertStatus(409);
        Mail::assertSent(ShopOrderSent::class, 1);
        $this->signIn($owner)->put(route('admin.shop.parcel.update', $parcel), ['carrier_name' => 'Example Post', 'tracking' => 'XY2'])->assertSessionHasNoErrors();
        $this->assertSame(['XY2', 'XY2'], [$parcel->refresh()->tracking, $order->refresh()->tracking]);
        $this->assertSame(['placed' => 0, 'paid' => 1, 'sent' => 1, 'tracking' => 1], collect(['placed', 'paid', 'sent', 'tracking'])->mapWithKeys(fn ($e) => [$e => $order->events()->where('event', $e)->count()])->all());
    }

    public function test_a_prepared_parcel_can_be_taken_apart_again(): void
    {
        $order = $this->order($this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 2], ['do' => 'prepare']);
        $this->send($order, [$line => 1])->assertSessionHasErrors('pieces');
        $this->mark(Shipment::query()->sole(), 'cancelled')->assertSessionHasNoErrors();
        $this->send($order, [$line => 2])->assertSessionHasNoErrors();
        $this->assertSame(['M' => 8, 'L' => 10], $order->items()->sole()->product->options);
    }

    public function test_an_undeliverable_parcel_comes_back_and_its_pieces_are_sent_again(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 2]);
        $parcel = Shipment::query()->sole();
        $this->mark($parcel, 'undeliverable', ['reason' => 'address'])->assertSessionHasNoErrors();
        $this->assertSame(['problem', 'Problem with a parcel'], [$order->refresh()->shipping_state, $order->statusLabel()]);
        $this->mark($parcel, 'undeliverable', ['reason' => 'made up'])->assertStatus(302)->assertSessionHasErrors('reason');
        $this->get('/shop/order/'.$order->uuid)->assertSee('could not be delivered');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.orders', ['show' => 'problems']))->assertOk()->assertSee($order->number());
        $this->mark($parcel, 'returned')->assertSessionHasNoErrors();
        $this->assertSame(['M' => 8, 'L' => 10], $shirt->refresh()->options, 'they are here again, but still belong to this buyer');
        $this->send($order, [$line => 2])->assertSessionHasNoErrors();
        $this->assertSame(['M' => 8, 'L' => 10], $shirt->refresh()->options);
        $this->assertSame('sent', $order->refresh()->shipping_state);
        $this->assertSame(['sent', 'undeliverable', 'returned'], $parcel->events()->pluck('status')->all());
        $this->assertSame('address', $parcel->events()->where('status', 'undeliverable')->sole()->reason);
        $this->mark($parcel, 'delivered')->assertStatus(409);
    }

    public function test_what_came_back_into_the_stock_leaves_it_again_only_once(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 2]);
        $this->mark($first = Shipment::query()->sole(), 'returned', ['put_back' => 1])->assertSessionHasNoErrors();
        $this->assertSame(10, $shirt->refresh()->options['M']);
        $this->send($order, [$line => 1]);
        $this->assertSame(9, $shirt->refresh()->options['M']);
        // Refunding puts back what is still out, never the same piece twice.
        app(ShopCheckout::class)->markRefunded($order, null, true);
        $this->assertSame(10, $shirt->refresh()->options['M']);
        $this->assertSame(2, $first->items()->sole()->put_back);
    }

    public function test_a_lost_parcel_is_replaced_from_the_stock(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 2]);
        $this->mark(Shipment::query()->sole(), 'lost')->assertSessionHasNoErrors();
        $this->assertSame('problem', $order->refresh()->shipping_state);
        $this->send($order, [$line => 2])->assertSessionHasNoErrors();
        $this->assertSame(6, $shirt->refresh()->options['M']);
        // The first one turns up after all: both are with the buyer, or on their way.
        $this->mark(Shipment::query()->orderBy('id')->first(), 'delivered')->assertStatus(409);
        // The lost ones never come back.
        app(ShopCheckout::class)->markRefunded($order, null, true);
        $this->assertSame(8, $shirt->refresh()->options['M']);
    }

    public function test_a_damaged_parcel_is_replaced_and_its_pieces_are_not_sold_again(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 1]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 1]);
        $parcel = Shipment::query()->sole();
        $this->mark($parcel, 'delivered');
        $this->mark($parcel, 'damaged')->assertSessionHasNoErrors();
        $this->assertSame('problem', $order->refresh()->shipping_state);
        $this->get('/shop/order/'.$order->uuid)->assertSee('It was damaged on the way');
        $this->send($order, [$line => 1])->assertSessionHasNoErrors();
        $this->assertSame([8, 'sent'], [$shirt->refresh()->options['M'], $order->refresh()->shipping_state]);
    }

    public function test_a_refund_and_a_returned_parcel_put_the_same_pieces_back_only_once(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 2]);
        $this->send($order, [$order->items()->sole()->id => 2]);
        $this->assertSame(8, $shirt->refresh()->options['M']);
        app(ShopCheckout::class)->markRefunded($order, null, true);
        $this->assertSame([10, 2], [$shirt->refresh()->options['M'], $order->items()->sole()->put_back]);
        $this->mark($parcel = Shipment::query()->sole(), 'returned', ['put_back' => 1])->assertSessionHasNoErrors();
        $this->assertSame([10, 0], [$shirt->refresh()->options['M'], $parcel->items()->sole()->put_back]);
    }

    public function test_after_a_refund_only_what_is_still_out_comes_back(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 3]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 1]);
        $this->send($order, [$line => 2]);
        [$lost, $sent] = $order->shipments()->get()->all();
        $this->mark($lost, 'lost');
        app(ShopCheckout::class)->markRefunded($order, null, true);
        $this->assertSame(9, $shirt->refresh()->options['M'], 'the lost one is not here');
        $this->mark($sent, 'returned', ['put_back' => 1])->assertSessionHasNoErrors();
        $this->assertSame(9, $shirt->refresh()->options['M'], 'the refund put these two back already');
        $this->mark($lost, 'returned', ['put_back' => 1])->assertSessionHasNoErrors();
        $this->assertSame([10, 1], [$shirt->refresh()->options['M'], $lost->items()->sole()->put_back], 'it turned up');
        // Without the tick at the refund, the parcel still brings its pieces back.
        $other = $this->order($shirt, ['L' => 2]);
        $this->send($other, [$other->items()->sole()->id => 2]);
        app(ShopCheckout::class)->markRefunded($other, null);
        $this->mark($other->shipments()->sole(), 'returned', ['put_back' => 1]);
        $this->assertSame(['M' => 10, 'L' => 10], $shirt->refresh()->options);
    }

    public function test_pressing_the_button_twice_sends_one_parcel(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 4]);
        $line = $order->items()->sole()->id;
        $page = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->getContent();
        $this->assertMatchesRegularExpression('/parcels" data-once>/', $page);
        $this->assertSame(1, preg_match('/name="form" value="([0-9a-f-]{36})"/', $page, $form));
        foreach ([1, 2] as $press) {
            $this->send($order, [$line => 2], ['form' => $form[1]])->assertSessionHasNoErrors()->assertRedirect(route('admin.shop.order', $order));
        }
        $this->assertSame([1, null], [Shipment::query()->count(), $order->refresh()->sent_at]);
        Mail::assertSent(ShopOrderSent::class, 1);
        $this->assertDatabaseCount('audit_logs', \DB::table('audit_logs')->where('event', '!=', 'shop.parcel_sent')->count() + 1);
        $this->send($order, [$line => 2], ['form' => ''])->assertSessionHasErrors('form');
        $this->send($order, [$line => 2])->assertSessionHasNoErrors();
        $this->assertSame(2, Shipment::query()->count());
    }

    public function test_a_lost_parcel_that_turns_up_finishes_the_order(): void
    {
        $order = $this->order($this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 1]);
        $this->mark($first = Shipment::query()->sole(), 'lost');
        $this->send($order, [$line => 1]);
        $this->assertTrue($order->refresh()->toSend(), 'one piece is still lost');
        $this->mark($first, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame([false, 'sent'], [$order->refresh()->toSend(), $order->shipping_state]);
        Mail::assertSent(ShopOrderSent::class, 2);
        // The one button has nothing left to send: no empty parcel, no third email.
        $order->update(['sent_at' => null]);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.order.sent', $order), ['tracking' => 'AB1'])->assertStatus(409);
        $this->assertSame(2, Shipment::query()->count());
        Mail::assertSent(ShopOrderSent::class, 2);
    }

    public function test_weight_and_cost_typed_when_a_packed_parcel_leaves_are_kept(): void
    {
        $order = $this->order($this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 1], ['do' => 'prepare']);
        $this->mark($parcel = Shipment::query()->sole(), 'sent', ['carrier_name' => 'Example Post', 'tracking' => 'XY1', 'weight' => '0.6', 'cost' => '1,500', 'cost_currency' => 'NGN'])->assertSessionHasNoErrors();
        $this->assertSame([600, 150000, 'NGN', 'XY1'], array_values($parcel->refresh()->only(['weight_grams', 'cost_minor', 'cost_currency', 'tracking'])));
        // Somebody without the right to money neither sees nor clears the cost.
        $this->signIn($this->staff('warehouse_manager'))->put(route('admin.shop.parcel.update', $parcel), ['carrier_name' => 'Example Post', 'tracking' => 'XY2', 'weight' => '0.7'])->assertSessionHasNoErrors();
        $this->assertSame([700, 150000, 'XY2'], array_values($parcel->refresh()->only(['weight_grams', 'cost_minor', 'tracking'])));
    }

    public function test_pieces_owed_are_taken_from_the_stock_only_when_they_leave(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 1]]);
        $order = $this->order($shirt, ['M' => 3]);
        $line = $order->items()->sole();
        $this->assertSame([0, 2], [$shirt->refresh()->options['M'], $line->owed]);
        $this->send($order, [$line->id => 1]);
        $this->assertSame(2, $line->refresh()->owed);
        $this->assertSame([], Stock::waiting([$shirt->id])[$shirt->id] ?? []);
        $shirt->update(['options' => ['M' => 5]]);
        $this->send($order, [$line->id => 2]);
        $this->assertSame([3, 0], [$shirt->refresh()->options['M'], $line->refresh()->owed]);
        $this->assertNotNull($order->refresh()->sent_at);
    }

    public function test_pieces_that_wait_for_their_parcel_count_as_on_the_shelf(): void
    {
        $order = $this->order($shirt = $this->shirt(), ['M' => 4]);
        $line = $order->items()->sole()->id;
        $this->assertSame(['M' => 4], Stock::waiting([$shirt->id])[$shirt->id]);
        $this->send($order, [$line => 3]);
        $this->assertSame(['M' => 1], Stock::waiting([$shirt->id])[$shirt->id]);
        $this->mark(Shipment::query()->sole(), 'returned');
        $this->assertSame(['M' => 4], Stock::waiting([$shirt->id])[$shirt->id]);
    }

    public function test_delivered_is_told_and_costs_are_seen_only_with_the_right_to_money(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $line = $order->items()->sole()->id;
        $this->send($order, [$line => 1], ['cost' => '1,500', 'cost_currency' => 'NGN']);
        $parcel = Shipment::query()->sole();
        $this->assertSame([150000, 'NGN'], [$parcel->cost_minor, $parcel->cost_currency]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertSee('₦1,500');
        $this->signIn($this->staff('warehouse_manager'))->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('₦1,500');
        $this->mark($parcel, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame(['delivered', 'Delivered'], [$order->refresh()->shipping_state, $order->statusLabel()]);
        $this->assertNotNull($parcel->refresh()->delivered_at);
        $this->get('/shop/order/'.$order->uuid)->assertSee('Delivered on');
    }

    public function test_customs_papers_hold_only_what_the_owner_entered(): void
    {
        $shirt = $this->shirt();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop.edit', $shirt))->assertSee(route('admin.shop.parcel.product', $shirt));
        $this->signIn($owner)->get(route('admin.shop.parcel.product', $shirt))->assertOk()->assertSee('Weight');
        $order = $this->order($shirt, ['M' => 2], ['delivery' => ['name' => 'Kofi Example', 'country' => 'GH', 'street' => '3 Example Lane', 'city' => 'Accra', 'region' => '', 'postcode' => '', 'phone' => '+233 1']]);
        $this->send($order, [$order->items()->sole()->id => 2], ['do' => 'prepare']);
        $parcel = Shipment::query()->sole();
        $this->signIn($owner)->get(route('admin.shop.parcel.paper', [$parcel, 'customs']))->assertOk()->assertSee('Example shirt')->assertSee('No customs details')->assertDontSee('HS code:')->assertDontSee('10,000');
        $this->signIn($owner)->put(route('admin.shop.parcel.product.update', $shirt), ['weight' => '0.2', 'length' => '30', 'width' => '20,5', 'height' => '3', 'customs_name' => 'T-shirt, example', 'hs_code' => '0000.00', 'origin_country' => 'NG', 'declared' => ['NGN' => '7,000']])->assertSessionHasNoErrors();
        $this->assertSame([200, 300, 205, 30, ['NGN' => 700000]], array_values(ProductParcel::query()->sole()->only(['weight_grams', 'length_mm', 'width_mm', 'height_mm', 'declared'])));
        $this->signIn($owner)->get(route('admin.shop.parcel.paper', [$parcel, 'customs']))->assertSee('T-shirt, example')->assertSee('0000.00')->assertSee('Nigeria')->assertSee('₦14,000')->assertSee('0.4 kg')->assertDontSee('No customs details');
        $this->signIn($owner)->put(route('admin.shop.parcel.product.update', $shirt), ['weight' => 'a lot', 'hs_code' => 'abc', 'length' => '-3'])->assertSessionHasErrors(['weight', 'hs_code', 'length']);
        $this->signIn($this->staff('warehouse_manager'))->put(route('admin.shop.parcel.product.update', $shirt), ['weight' => '1'])->assertForbidden();
        $home = $this->order($shirt, ['M' => 1]);
        $this->send($home, [$home->items()->sole()->id => 1], ['do' => 'prepare']);
        $this->signIn($owner)->get(route('admin.shop.parcel.paper', [Shipment::query()->latest('id')->first(), 'customs']))->assertNotFound();
    }

    public function test_an_order_to_collect_says_so_from_the_mail_to_the_end(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1], ['pickup' => ['name' => 'Example desk', 'address' => '2 Example Road', 'hours' => 'Example hours'], 'delivery_method' => 'Collect it: Example desk']);
        $this->assertSame('To get ready', $order->statusLabel());
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertSee('Example desk')->assertSee('It is ready. Tell the buyer');
        $this->get('/shop/order/'.$order->uuid)->assertSee('We email you when you can collect it.');
        $this->send($order, [$order->items()->sole()->id => 1])->assertSessionHasNoErrors();
        Mail::assertSent(ShopOrderSent::class, fn (ShopOrderSent $mail) => str_contains($mail->render(), '2 Example Road') && str_contains($mail->render(), 'Example hours') && ! str_contains($mail->render(), 'on its way') && $mail->subject === 'Your order is ready to collect');
        $this->assertSame('Ready to collect', $order->refresh()->statusLabel());
        $parcel = Shipment::query()->sole();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.parcel.paper', [$parcel, 'label']))->assertNotFound();
        $this->mark($parcel, 'delivered');
        $this->assertSame('Collected', $order->refresh()->statusLabel());
    }

    public function test_the_one_button_still_sends_everything_that_is_left(): void
    {
        Setting::put(ShopSwitch::Parcels->key(), false);
        $order = $this->order($this->shirt(), ['M' => 2, 'L' => 1]);
        $line = $order->items()->orderBy('id')->first()->id;
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertSee('I have sent it. Tell the buyer')->assertDontSee('name="pieces', false);
        $this->signIn($owner)->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line => 1], 'do' => 'send'])->assertNotFound();
        Setting::put(ShopSwitch::Parcels->key(), true);
        $this->send($order, [$line => 1]);
        $this->signIn($owner)->post(route('admin.shop.order.sent', $order), ['tracking' => 'ALL 1'])->assertSessionHasNoErrors();
        $this->assertSame([1, 2], $order->shipments()->get()->map(fn (Shipment $s) => (int) $s->items()->sum('quantity'))->all());
        $this->assertNotNull($order->refresh()->sent_at);
        $this->assertSame('ALL 1', $order->tracking);
    }

    public function test_an_order_sent_before_there_were_parcels_keeps_working(): void
    {
        $order = $this->order($this->shirt(), ['M' => 2]);
        $order->update(['sent_at' => now()->subDay(), 'tracking' => 'OLD 1']);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertOk()->assertSee('OLD 1');
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('OLD 1');
        $this->send($order, [$order->items()->sole()->id => 1])->assertSessionHasErrors('pieces');
        $this->signIn($owner)->post(route('admin.shop.order.sent', $order), ['tracking' => 'OLD 2'])->assertSessionHasNoErrors();
        $this->assertSame(['OLD 2', 2], [$order->refresh()->tracking, (int) $order->shipments()->sole()->items()->sum('quantity')]);
        Mail::assertNotSent(ShopOrderSent::class);
        $this->mark($order->shipments()->sole(), 'returned')->assertSessionHasNoErrors();
        $this->send($order, [$order->items()->sole()->id => 1])->assertSessionHasNoErrors();
    }

    public function test_tracking_links_lead_only_to_the_owners_https_address(): void
    {
        foreach (['https://track.example.com/{number}', 'https://example.com/a?b=1&n={number}#x'] as $good) {
            $this->assertTrue(Tracking::isPattern($good), $good);
        }
        foreach (['http://example.com/{number}', 'https://{number}.example.com/', 'https://example.com{number}/', 'https://example.com/', 'https://example.com/{number}/{number}', 'javascript:alert({number})', 'https://user@example.com/{number}', 'https://example.com/"><b>{number}', 'https://localhost/{number}'] as $bad) {
            $this->assertFalse(Tracking::isPattern($bad), $bad);
        }
        $this->assertSame('https://example.com/%3Fa%26b%2F..%2F', Tracking::link('https://example.com/{number}', '?a&b/../'));
        $this->assertNull(Tracking::link('https://example.com/{number}', ' '));
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put(route('admin.shop.delivery.update'), ['carriers' => [['name' => 'Example', 'pattern' => 'http://example.com/{number}']]])->assertSessionHasErrors('carriers.0.pattern');
        $this->signIn($owner)->put(route('admin.shop.delivery.update'), ['carriers' => [['name' => 'Example', 'pattern' => 'https://example.com/{number}'], ['name' => '']]])->assertSessionHasNoErrors();
        $this->signIn($owner)->get(route('admin.shop.delivery'))->assertOk()->assertSee('https://example.com/{number}')->assertSee('Deutsche Post')->assertSee('business contract');
        foreach (Carriers::closed() as $carrier) {
            $this->assertNotNull($carrier->needs());
            try {
                $carrier->book(['carrier_name' => null, 'tracking' => null]);
                $this->fail($carrier->name().' books without a connection');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_parcels_history_cannot_be_changed_and_numbers_go_with_the_address(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $this->send($order, [$order->items()->sole()->id => 1], ['tracking' => 'AB1', 'carrier_name' => 'Example']);
        $this->assertStringContainsString('13 months', $this->get('/privacy')->getContent());
        $this->get('/privacy')->assertSee('customs paper')->assertSee('tracking number');
        $this->travel(14)->months();
        app(ShopCheckout::class)->prune();
        $this->assertSame([null, null], [Shipment::query()->sole()->tracking, $order->refresh()->delivery]);
        $this->assertNull($order->tracking);
        $this->expectException(\LogicException::class);
        Shipment::query()->sole()->events()->firstOrFail()->update(['status' => 'lost']);
    }

    public function test_sending_works_before_the_new_tables_are_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tables cannot be taken away inside a test there.');
        }
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_26_003001_shop_parcels.php']);
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        Setting::put('shop.pickups', [['id' => 'desk', 'name' => 'Example desk', 'country' => 'NG', 'address' => 'Example', 'hours' => null, 'prices' => ['NGN' => 0]]]);
        $order = $this->order($shirt = $this->shirt(), ['M' => 1]);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertOk()->assertSee('Send the parcel');
        $this->signIn($owner)->post(route('admin.shop.order.sent', $order), ['tracking' => 'AB1'])->assertSessionHasNoErrors();
        $this->assertNotNull($order->refresh()->sent_at);
        Mail::assertSent(ShopOrderSent::class, 1);
        foreach ([route('shop.order', $order->uuid), route('admin.shop.delivery'), route('admin.shop.orders'), route('admin.shop.stock'), route('admin.shop.edit', $shirt), route('admin.shop'), '/shop/example-shirt', '/cart', '/privacy'] as $page) {
            $this->assertSame(200, $this->get($page)->getStatusCode(), $page);
        }
        $this->get(route('admin.shop.parcel.product', $shirt))->assertNotFound();
        app(ShopCheckout::class)->prune();
        $this->artisan('migrate');
    }
}
