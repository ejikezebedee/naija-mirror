<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopOrderSent;
use App\Models\Product;
use App\Models\ProductionJob;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\StaffGrant;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Services\Shop\Care\CustomerFile;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Stock;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Working on orders in the office: notes, tags, holds, filters, several orders at once, and changes before a parcel leaves. All data here is example data. */
class ShopOrderDeskTest extends TestCase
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
        $shirt = Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 10, 'L' => 10, 'XL' => 0], 'published' => true]);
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

    private function hold(ShopOrder $order, string $reason = 'address'): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('admin.shop.order.hold', $order), ['reason' => $reason]);
    }

    private function supply(ShopOrder $order, array $with = []): SupplierOrder
    {
        $item = $order->items()->sole();
        $supplier = Supplier::query()->firstOrCreate(['name' => 'Example Prints']);
        $supply = SupplierOrder::query()->create($with + ['order_id' => $order->id, 'supplier_id' => $supplier->id, 'currency' => 'NGN', 'delivery_minor' => 0]);
        $supply->lines()->create(['item_id' => $item->id, 'product_id' => $item->product_id, 'option' => 'M', 'name' => 'Example shirt', 'quantity' => 1, 'unit_minor' => 100]);

        return $supply;
    }

    private function job(ShopOrder $order): ProductionJob
    {
        $item = $order->items()->sole();

        return ProductionJob::query()->create(['kind' => 'order', 'status' => 'waiting', 'order_id' => $order->id, 'item_id' => $item->id, 'product_id' => $item->product_id, 'option' => 'M', 'name' => 'Example shirt', 'quantity' => 1, 'form' => (string) \Str::uuid()]);
    }

    public function test_a_note_and_a_tag_stay_in_the_office_and_go_with_the_buyer(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $owner = $this->staff(Role::Owner, ['name' => 'Example Colleague']);
        $this->signIn($owner)->post(route('admin.shop.order.note', $order), ['note' => 'Example words about the parcel'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.tag', $order), ['tag' => '  gift   order '])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.tag', $order), ['tag' => 'gift order'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.order', $order))->assertOk()->assertSee('Example words about the parcel')->assertSee('Example Colleague')->assertSee('gift order');
        $this->assertStringNotContainsString('Example words', (string) DB::table('shop_order_notes')->value('body'));
        $this->assertSame(1, DB::table('shop_order_tags')->count());
        $this->get(route('shop.order', $order->uuid))->assertOk()->assertDontSee('Example words')->assertDontSee('gift order');
        // Notes may name the buyer, so nobody reads them without that right.
        $this->signIn($this->staff(Role::ProductionManager))->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('Example words')->assertSee('gift order');
        $this->post(route('admin.shop.order.note', $order), ['note' => 'No'])->assertForbidden();
        $this->signIn($owner)->post(route('admin.shop.order.note', $order), ['note' => ''])->assertSessionHasErrors('note');

        $this->assertSame([1, ['gift order']], [CustomerFile::exported($order->email_hash)['notes'], CustomerFile::exported($order->email_hash)['tags']]);
        $this->travel(14)->months();
        CustomerFile::prune();
        $this->assertSame([0, 0], [DB::table('shop_order_notes')->count(), DB::table('shop_order_tags')->count()]);
        $this->signIn($owner)->post(route('admin.shop.order.note', $order), ['note' => 'Another']);
        $this->post(route('admin.shop.order.tag', $order), ['tag' => 'again']);
        CustomerFile::forget($order->email_hash);
        $this->assertSame([0, 0], [DB::table('shop_order_notes')->count(), DB::table('shop_order_tags')->count()]);
    }

    public function test_a_note_and_a_tag_can_be_taken_away_again(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $other = $this->order(Product::query()->sole(), ['M' => 1]);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.order.note', $order), ['note' => 'Wrong']);
        $this->post(route('admin.shop.order.tag', $order), ['tag' => 'wrong']);
        $note = (int) DB::table('shop_order_notes')->value('id');
        $this->delete(route('admin.shop.order.note.forget', [$other, $note]))->assertNotFound();
        $this->delete(route('admin.shop.order.note.forget', [$order, $note]))->assertRedirect();
        $this->delete(route('admin.shop.order.untag', $order), ['tag' => 'wrong'])->assertRedirect();
        $this->assertSame([0, 0], [DB::table('shop_order_notes')->count(), DB::table('shop_order_tags')->count()]);
    }

    public function test_an_order_on_hold_is_not_sent_by_any_way(): void
    {
        $order = $this->order($this->shirt(), ['M' => 2]);
        $line = $order->items()->sole()->id;
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line => 1], 'do' => 'prepare', 'form' => (string) \Str::uuid()])->assertSessionHasNoErrors();
        $this->hold($order)->assertSessionHasNoErrors();
        $this->get(route('admin.shop.order', $order))->assertSee('On hold')->assertSee('The address must be checked')->assertDontSee('I have sent it. Tell the buyer');
        $this->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line => 1], 'do' => 'send', 'form' => (string) \Str::uuid()])->assertSessionHasErrors('hold');
        $this->post(route('admin.shop.order.sent', $order))->assertSessionHasErrors('hold');
        $this->post(route('admin.shop.parcel.status', $order->shipments()->sole()), ['status' => 'sent'])->assertSessionHasErrors('hold');
        Mail::assertNotSent(ShopOrderSent::class);
        $this->assertNull($order->refresh()->sent_at);
        $this->assertTrue($order->events()->where('event', 'held')->exists());

        $this->post(route('admin.shop.order.release', $order))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.sent', $order))->assertSessionHasNoErrors();
        $this->assertNotNull($order->refresh()->sent_at);
        // One that has left cannot be held, but its tracking can be corrected.
        $this->hold($order)->assertSessionHasErrors('hold');
        $this->post(route('admin.shop.order.sent', $order), ['tracking' => 'AB 1'])->assertSessionHasNoErrors();
        $this->assertSame('AB 1', $order->refresh()->tracking);
    }

    public function test_an_order_on_hold_costs_no_money_at_a_supplier(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $supplier = Supplier::query()->create(['name' => 'Example Prints']);
        $draft = SupplierOrder::query()->create(['order_id' => $order->id, 'supplier_id' => $supplier->id, 'currency' => 'NGN', 'delivery_minor' => 0]);
        $draft->lines()->create(['item_id' => $order->items()->sole()->id, 'product_id' => $order->items()->sole()->product_id, 'option' => 'M', 'name' => 'Example shirt', 'quantity' => 1, 'unit_minor' => 100]);
        $this->signIn($this->staff(Role::Owner));
        $this->hold($order, 'payment')->assertSessionHasNoErrors();
        try {
            app(\App\Services\Shop\Suppliers\SupplierOrders::class)->approve($draft, true, auth()->user());
            $this->fail('It was approved.');
        } catch (\Illuminate\Validation\ValidationException $no) {
            $this->assertStringContainsString('on hold', $no->getMessage());
        }
        $this->assertSame('draft', $draft->refresh()->status);
    }

    public function test_the_list_shows_what_somebody_looks_for(): void
    {
        $shirt = $this->shirt();
        $cap = $this->shirt(['name' => 'Example cap', 'slug' => 'example-cap', 'options' => ['One' => 5]]);
        $a = $this->order($shirt, ['M' => 1]);
        $b = $this->order($cap, ['One' => 1]);
        $c = $this->order($shirt, ['L' => 1]);
        $a->update(['paid_at' => now()->subDays(20)]);
        $colleague = $this->staff(Role::StoreManager, ['name' => 'Example Colleague']);
        $this->signIn($this->staff(Role::Owner));
        $this->hold($b);
        $this->post(route('admin.shop.order.tag', $a), ['tag' => 'vip']);
        $this->post(route('admin.shop.order.assign', $c), ['user' => $colleague->id])->assertSessionHasNoErrors();
        app(ShopCheckout::class)->markSent($c, null);
        $sees = function (array $filter, array $yes): void {
            $page = $this->get(route('admin.shop.orders', $filter))->assertOk();
            foreach (ShopOrder::query()->get() as $one) {
                in_array($one->id, array_map(fn (ShopOrder $o) => $o->id, $yes), true) ? $page->assertSee(route('admin.shop.order', $one)) : $page->assertDontSee(route('admin.shop.order', $one).'"', false);
            }
        };
        $sees([], [$a, $b, $c]);
        $sees(['show' => 'to-send'], [$a]);
        $sees(['show' => 'held'], [$b]);
        $sees(['show' => 'sent'], [$c]);
        $sees(['tag' => 'vip'], [$a]);
        $sees(['user' => $colleague->id], [$c]);
        $sees(['user' => 'none'], [$a, $b]);
        $sees(['product' => $cap->id], [$b]);
        $sees(['from' => now()->subDays(5)->toDateString()], [$b, $c]);
        $sees(['to' => now()->subDays(5)->toDateString()], [$a]);
        $sees(['product' => $shirt->id, 'show' => 'to-send'], [$a]);
        $this->get(route('admin.shop.orders', ['from' => 'nonsense', 'product' => ['x'], 'show' => ['y'], 'tag' => ['z']]))->assertOk();
    }

    public function test_an_order_goes_only_to_somebody_who_may_work_on_it(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $author = $this->staff(Role::Author);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.order.assign', $order), ['user' => $author->id])->assertSessionHasErrors('user');
        $keeper = $this->staff(Role::WarehouseManager, ['name' => 'Example Keeper']);
        $this->post(route('admin.shop.order.assign', $order), ['user' => $keeper->id])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.order', $order))->assertSee('Example Keeper');
        $this->post(route('admin.shop.order.assign', $order), ['user' => ''])->assertSessionHasNoErrors();
        $this->assertNull($order->refresh()->assigned_to);
    }

    public function test_several_orders_get_the_same_small_step_and_never_a_parcel_or_money(): void
    {
        $shirt = $this->shirt();
        [$a, $b, $c] = [$this->order($shirt, ['M' => 1]), $this->order($shirt, ['M' => 2, 'L' => 1]), $this->order($shirt, ['L' => 1])];
        app(ShopCheckout::class)->markSent($c, null);
        $this->signIn($this->staff(Role::Owner));
        $do = fn (string $what, array $with = []) => $this->post(route('admin.shop.orders.together'), $with + ['orders' => [$a->id, $b->id, $c->id], 'do' => $what]);
        $do('tag', ['tag' => 'market'])->assertSessionHasNoErrors();
        $this->assertSame(3, DB::table('shop_order_tags')->where('tag', 'market')->count());
        $do('untag', ['tag' => 'market']);
        $this->assertSame(0, DB::table('shop_order_tags')->count());
        $do('hold', ['reason' => 'stock'])->assertSessionHas('message', '2 of 3 orders changed.');
        $this->assertSame([true, true, false], [$a->refresh()->held_at !== null, $b->refresh()->held_at !== null, $c->refresh()->held_at !== null]);
        $do('release');
        $this->assertNull($a->refresh()->held_at);
        foreach (['send', 'refund', 'delete', 'pay'] as $never) {
            $do($never)->assertSessionHasErrors('do');
        }
        $do('tag')->assertSessionHasErrors('tag');
        $do('hold')->assertSessionHasErrors('reason');
        $this->assertNull($a->refresh()->sent_at);

        // One list for the shelf: how many of each, then what goes into which parcel.
        $this->hold($a);
        $page = $this->get($do('pick')->headers->get('Location'))->assertOk()->assertSee('Example shirt')->assertSee($b->number())->assertSee($a->number().' is on hold')->assertDontSee('Ada Obi')->assertDontSee('ada@example.com');
        $this->assertStringContainsString('<td>2</td>', (string) $page->getContent());
        $this->post(route('admin.shop.orders.together'), ['do' => 'tag', 'tag' => 'x'])->assertSessionHasErrors('orders');
        $this->signIn($this->staff(Role::FinanceManager))->post(route('admin.shop.orders.together'), ['orders' => [$b->id], 'do' => 'hold', 'reason' => 'stock'])->assertForbidden();
    }

    public function test_a_corrected_address_follows_the_rules_of_the_country_of_the_order(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $order->update(['delivery' => ['country' => 'DE', 'city' => 'Berlin', 'postcode' => '10115'] + $order->delivery]);
        $new = ['name' => 'Ada Obi', 'street' => '2 Example Road', 'city' => 'Berlin', 'region' => '', 'phone' => '+49 801'];
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.order.address', $order), ['postcode' => '1'] + $new)->assertSessionHasErrors('postcode');
        $this->put(route('admin.shop.order.address', $order), ['postcode' => '10117'] + $new)->assertSessionHasNoErrors();
        $this->assertSame('10117', $order->refresh()->delivery['postcode']);
    }

    public function test_the_address_is_corrected_before_the_parcel_leaves(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $new = ['name' => 'Ada Obi', 'street' => '2 Example Road', 'city' => 'Enugu', 'region' => 'Enugu', 'postcode' => '400001', 'phone' => '+234 801'];
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.order.address', $order), $new)->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(['2 Example Road', 'NG', '400001'], [$order->delivery['street'], $order->delivery['country'], $order->delivery['postcode']]);
        $this->assertTrue($order->events()->where('event', 'address')->exists());
        $this->assertStringNotContainsString('Example Road', (string) json_encode(DB::table('shop_order_events')->get()).json_encode(DB::table('audit_logs')->get()));
        $this->put(route('admin.shop.order.address', $order), ['street' => ''] + $new)->assertSessionHasErrors('street');
        // A country is another delivery price: that is not changed here.
        $this->put(route('admin.shop.order.address', $order), ['country' => 'DE'] + $new)->assertSessionHasNoErrors();
        $this->assertSame('NG', $order->refresh()->delivery['country']);
        $this->signIn($this->staff(Role::ProductionManager))->put(route('admin.shop.order.address', $order), $new)->assertForbidden();
        app(ShopCheckout::class)->markSent($order, null);
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.order.address', $order), $new)->assertSessionHasErrors('address');
    }

    public function test_an_address_with_another_delivery_price_is_not_taken(): void
    {
        Setting::put('shop.zones', [['id' => 'zone1', 'name' => 'Example zone', 'countries' => [], 'states' => ['LA'], 'blocked' => false,
            'methods' => [['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 500000]]]]]]]);
        $this->assertNotSame(\App\Support\Shop::zone('NG', ''), \App\Support\Shop::zone('NG', 'Lagos'));
        $order = $this->order($this->shirt(), ['M' => 1]);
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.order.address', $order), ['name' => 'Ada Obi', 'street' => '2 Example Road', 'city' => 'Lagos', 'region' => 'Lagos', 'postcode' => '', 'phone' => '+234 801'])->assertSessionHasErrors('address');
        $this->assertSame('Enugu', $order->refresh()->delivery['city']);
    }

    public function test_a_size_is_changed_before_sending_and_the_stock_follows(): void
    {
        $shirt = $this->shirt();
        $order = $this->order($shirt, ['M' => 2]);
        $line = $order->items()->sole();
        $this->assertSame(8, $shirt->refresh()->options['M']);
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.order.size', [$order, $line]), ['size' => 'L'])->assertSessionHasNoErrors();
        $this->assertSame(['M' => 10, 'L' => 8, 'XL' => 0], $shirt->refresh()->options);
        $this->assertSame(['L', 2, 0], [$line->refresh()->option, $line->quantity, $line->owed]);
        $this->assertSame(2, DB::table('stock_movements')->where('reason', 'swapped')->count());
        $this->assertTrue($order->events()->where('event', 'size')->exists());
        // Nothing left of it, no such size, and the same one again.
        foreach (['XL', 'S', 'L'] as $no) {
            $this->put(route('admin.shop.order.size', [$order, $line]), ['size' => $no])->assertSessionHasErrors('size');
        }
        // A packed piece must be unpacked first.
        $this->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line->id => 1], 'do' => 'prepare', 'form' => (string) \Str::uuid()]);
        $this->put(route('admin.shop.order.size', [$order, $line]), ['size' => 'M'])->assertSessionHasErrors('size');
        $this->assertSame(['M' => 10, 'L' => 8, 'XL' => 0], $shirt->refresh()->options);
    }

    public function test_the_orders_come_as_a_table_with_only_what_a_person_may_see(): void
    {
        $order = $this->order($this->shirt(['name' => '=Example shirt']), ['M' => 1]);
        $all = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.orders.csv'))->assertOk()->streamedContent();
        foreach ([$order->number(), 'Ada Obi', 'ada@example.com', '12000.00', "'=Example shirt"] as $there) {
            $this->assertStringContainsString($there, $all);
        }
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.orders_exported']);
        $some = $this->signIn($this->staff(Role::ProductionManager))->get(route('admin.shop.orders.csv'))->assertOk()->streamedContent();
        $this->assertStringContainsString($order->number(), $some);
        foreach (['Ada Obi', 'ada@example.com', '12000.00'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $some);
        }
        $this->assertStringNotContainsString($order->number(), $this->get(route('admin.shop.orders.csv', ['show' => 'sent']))->streamedContent());
    }

    public function test_switched_off_the_orders_are_as_they_were(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $this->signIn($this->staff(Role::Owner));
        $this->hold($order);
        Setting::put(ShopSwitch::OrderDesk->key(), false);
        $this->get(route('admin.shop.orders'))->assertOk()->assertDontSee('name="do"', false);
        $this->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('On hold');
        $this->post(route('admin.shop.order.note', $order), ['note' => 'x'])->assertNotFound();
        $this->post(route('admin.shop.order.sent', $order))->assertSessionHasNoErrors();
        $this->assertNotNull($order->refresh()->sent_at);
    }

    public function test_an_order_on_hold_is_not_packed_and_not_made(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $line = $order->items()->sole();
        $job = $this->job($order);
        $this->signIn($this->staff(Role::Owner));
        $this->hold($order)->assertSessionHasNoErrors();
        $this->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line->id => 1], 'do' => 'prepare', 'form' => (string) \Str::uuid()])->assertSessionHasErrors('hold');
        $this->assertSame(0, $order->shipments()->count());
        $this->post(route('admin.shop.production.step', [$job, 'making']))->assertSessionHasErrors('job');
        $this->assertSame('waiting', $job->refresh()->status);
        $this->post(route('admin.shop.order.release', $order));
        $this->post(route('admin.shop.production.step', [$job, 'making']))->assertSessionHasNoErrors();
        $this->assertSame('making', $job->refresh()->status);
    }

    public function test_only_who_sends_parcels_holds_an_order_or_changes_a_size(): void
    {
        $order = $this->order($this->shirt(), ['M' => 1]);
        $line = $order->items()->sole();
        $this->signIn($this->staff(Role::CustomerSupport));
        $this->hold($order)->assertForbidden();
        $this->post(route('admin.shop.orders.together'), ['orders' => [$order->id], 'do' => 'hold', 'reason' => 'stock'])->assertForbidden();
        $this->put(route('admin.shop.order.size', [$order, $line]), ['size' => 'L'])->assertForbidden();
        // Who sees the buyer but sends nothing does not change where a parcel goes.
        $this->put(route('admin.shop.order.address', $order), ['name' => 'Ada Obi', 'street' => '2 Example Road', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 801'])->assertForbidden();
        // And who sends but may not see the buyer does not write an address either.
        $maker = $this->staff(Role::ProductionManager);
        StaffGrant::query()->create(['user_id' => $maker->id, 'ability' => 'shop.send']);
        $this->signIn($maker)->put(route('admin.shop.order.address', $order), ['name' => 'Ada Obi', 'street' => '2 Example Road', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 801'])->assertForbidden();
        $this->hold($order)->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::CustomerSupport))->post(route('admin.shop.order.release', $order))->assertForbidden();
        $this->assertNotNull($order->refresh()->held_at);
        $this->assertSame(['M', '1 Example Street'], [$line->refresh()->option, $order->delivery['street']]);
    }

    public function test_the_country_of_an_address_never_changes(): void
    {
        // Both countries in one zone, so the delivery price is the same and does not stop it.
        Setting::put('shop.zones', [['id' => 'zone1', 'name' => 'Example zone', 'countries' => ['NG', 'DE'], 'states' => [], 'blocked' => false,
            'methods' => [['id' => 'way1', 'name' => 'Example post', 'days' => null, 'free_from' => [], 'steps' => [['up_to' => null, 'prices' => ['NGN' => 500000]]]]]]]);
        $this->assertSame(\App\Support\Shop::zone('NG', ''), \App\Support\Shop::zone('DE', ''));
        $order = $this->order($this->shirt(), ['M' => 1]);
        app(\App\Services\Shop\OrderDesk::class)->correctAddress($order, ['country' => 'DE', 'street' => '2 Example Road'], null);
        $this->assertSame(['NG', '2 Example Road'], [$order->refresh()->delivery['country'], $order->delivery['street']]);
    }

    public function test_the_address_stays_when_somebody_has_it_already(): void
    {
        $new = ['name' => 'Ada Obi', 'street' => '2 Example Road', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 801'];
        $shirt = $this->shirt();
        $this->signIn($this->staff(Role::Owner));

        // One of two pieces is on its way.
        $order = $this->order($shirt, ['M' => 2]);
        $this->post(route('admin.shop.parcel.store', $order), ['pieces' => [$order->items()->sole()->id => 1], 'do' => 'send', 'form' => (string) \Str::uuid()])->assertSessionHasNoErrors();
        $this->put(route('admin.shop.order.address', $order), $new)->assertSessionHasErrors('address');
        $this->assertSame('1 Example Street', $order->refresh()->delivery['street']);

        // A supplier sends it straight to the buyer: a draft was not seen by anybody yet.
        $order = $this->order($shirt, ['M' => 1]);
        $supply = $this->supply($order, ['ship_to' => 'buyer']);
        $this->put(route('admin.shop.order.address', $order), ['street' => '3 Example Road'] + $new)->assertSessionHasNoErrors();
        $supply->forceFill(['status' => 'sent'])->save();
        $this->put(route('admin.shop.order.address', $order), $new)->assertSessionHasErrors('address');
        $this->assertSame('3 Example Road', $order->refresh()->delivery['street']);

        // The buyer collects it: only who comes for it can change.
        $order = $this->order($shirt, ['M' => 1], ['pickup' => ['name' => 'Example desk', 'address' => '4 Example Road', 'hours' => null]]);
        $this->put(route('admin.shop.order.address', $order), ['name' => 'Example Friend'] + $new)->assertSessionHasNoErrors();
        $this->assertSame(['Example Friend', '1 Example Street'], [$order->refresh()->delivery['name'], $order->delivery['street']]);
        $this->assertFalse(app(\App\Services\Shop\OrderDesk::class)->correctAddress($order, ['street' => '2 Example Road'], null));
        $this->assertSame('1 Example Street', $order->refresh()->delivery['street']);

        // It arrived, or the money went back: no parcel waits for an address.
        $order = $this->order($shirt, ['M' => 1]);
        app(ShopCheckout::class)->markSent($order, null);
        $this->post(route('admin.shop.parcel.status', $order->shipments()->sole()), ['status' => 'delivered'])->assertSessionHasNoErrors();
        $this->put(route('admin.shop.order.address', $order), $new)->assertSessionHasErrors('address');
        $order = $this->order($shirt, ['M' => 1]);
        $order->forceFill(['status' => ShopOrder::REFUNDED])->save();
        $this->put(route('admin.shop.order.address', $order), $new)->assertSessionHasErrors('address');
        $this->assertSame('1 Example Street', $order->refresh()->delivery['street']);
    }

    public function test_the_size_stays_when_the_piece_is_sent_ordered_made_or_coming_back(): void
    {
        $shirt = $this->shirt();
        $this->signIn($this->staff(Role::Owner));
        $refused = function (ShopOrder $order) use ($shirt): void {
            $before = $shirt->refresh()->options;
            $this->put(route('admin.shop.order.size', [$order, $order->items()->sole()]), ['size' => 'L'])->assertSessionHasErrors('size');
            $this->assertSame(['M', $before], [$order->items()->sole()->option, $shirt->refresh()->options]);
        };
        $sent = $this->order($shirt, ['M' => 1]);
        app(ShopCheckout::class)->markSent($sent, null);
        $refused($sent);

        $refunded = $this->order($shirt, ['M' => 1]);
        $refunded->forceFill(['status' => ShopOrder::REFUNDED])->save();
        $refused($refunded);

        $ordered = $this->order($shirt, ['M' => 1]);
        $supply = $this->supply($ordered);
        $refused($ordered);
        $supply->forceFill(['status' => 'cancelled'])->save();
        $this->put(route('admin.shop.order.size', [$ordered, $ordered->items()->sole()]), ['size' => 'L'])->assertSessionHasNoErrors();

        $made = $this->order($shirt, ['M' => 1]);
        $this->job($made);
        $refused($made);

        $back = $this->order($shirt, ['M' => 1]);
        $back->returns()->create(['uuid' => (string) \Str::uuid(), 'form' => (string) \Str::uuid(), 'number' => \App\Models\ShopReturn::freeNumber(), 'kind' => \App\Models\ShopReturn::RETURN, 'reason' => 'mind', 'wish' => 'money', 'status' => \App\Models\ShopReturn::ASKED]);
        $refused($back);

        // A line of another order is not found.
        $this->put(route('admin.shop.order.size', [$made, $ordered->items()->sole()]), ['size' => 'L'])->assertNotFound();
    }

    public function test_the_table_hides_names_and_amounts_each_for_itself(): void
    {
        $this->order($this->shirt(), ['M' => 1]);
        $table = fn (Role $role) => $this->signIn($this->staff($role))->get(route('admin.shop.orders.csv'))->assertOk()->streamedContent();
        $keeper = $table(Role::WarehouseManager);
        $this->assertStringContainsString('Ada Obi', $keeper);
        $this->assertStringNotContainsString('12000.00', $keeper);
        $books = $table(Role::FinanceManager);
        $this->assertStringContainsString('12000.00', $books);
        foreach (['Ada Obi', 'ada@example.com', '1 Example Street', '+234 800', 'Enugu'] as $buyer) {
            $this->assertStringNotContainsString($buyer, $books);
        }
        $this->signIn($this->staff(Role::Author))->get(route('admin.shop.orders.csv'))->assertForbidden();
    }
}
