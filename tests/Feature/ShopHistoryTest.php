<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopOrderEvent;
use App\Models\StockMovement;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\ContentCache;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** Commerce milestone 02: a code for every size, and a history of every stock change and every order. */
class ShopHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
    }

    private function form(array $with = []): array
    {
        return $with + ['name' => 'Example shirt', 'sku' => 'tnm-001', 'type' => 'clothing', 'prices' => ['NGN' => '8500'], 'sizes' => "M: 5\nXL: 3", 'published' => '1'];
    }

    private function shirt(array $with = []): Product
    {
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.store'), $this->form($with))->assertSessionHasNoErrors();

        return Product::query()->latest('id')->firstOrFail();
    }

    private function buy(Product $product, string $size, int $quantity = 1, array $with = []): TestResponse
    {
        $this->post('/cart', ['product' => $product->id, 'option' => $size, 'quantity' => $quantity])->assertSessionHasNoErrors();

        return $this->pay($with);
    }

    private function pay(array $with = []): TestResponse
    {
        return $this->post('/cart/checkout', $with + ['currency' => 'NGN', 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800 000 0000']);
    }

    /** @return list<array{string|null, string, int|null, int|null}> */
    private function movements(Product $product): array
    {
        return $product->movements()->reorder('id')->get()->map(fn (StockMovement $m) => [$m->option, $m->reason, $m->before, $m->after])->all();
    }

    public function test_every_size_gets_its_own_code(): void
    {
        $shirt = $this->shirt();
        $this->assertSame('TNM-001', $shirt->sku);
        $this->assertSame(['M' => 'TNM-001-M', 'XL' => 'TNM-001-XL'], $shirt->variants()->pluck('sku', 'option')->all());
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.store'), $this->form(['name' => 'Another']))->assertSessionHasErrors('sku');
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.store'), $this->form(['sku' => 'no spaces!']))->assertSessionHasErrors('sku');
        $plain = $this->shirt(['name' => 'No code', 'sku' => '']);
        $this->assertNull($plain->sku);
        $this->assertSame(2, $plain->variants()->whereNull('sku')->count());
    }

    public function test_sizes_that_look_alike_never_share_a_code(): void
    {
        $shirt = $this->shirt(['sizes' => "S/M: 1\nS M: 2"]);
        $this->assertCount(2, $shirt->variants()->pluck('sku')->filter()->unique());
        $other = $this->shirt(['name' => 'Bag', 'sku' => 'TNM-001-S-M', 'sizes' => '']);
        $this->assertSame('TNM-001-S-M-2', $other->variants()->sole()->sku);
        $long = $this->shirt(['name' => 'Long', 'sku' => str_repeat('A', 40), 'sizes' => str_repeat('щ', 40).': 1']);
        $this->assertLessThanOrEqual(90, strlen((string) $long->variants()->sole()->sku));
    }

    public function test_a_new_product_code_reaches_every_size(): void
    {
        $owner = $this->staff(Role::Owner);
        $bag = $this->shirt(['sizes' => '']);
        foreach (['TNM', 'TNM-2', 'TNM'] as $code) {
            $this->signIn($owner)->put(route('admin.shop.update', $bag), $this->form(['sizes' => '', 'sku' => $code]))->assertSessionHasNoErrors();
            $this->assertSame($code, $bag->variants()->sole()->sku);
        }
    }

    public function test_a_payment_counts_even_when_the_history_cannot_be_written(): void
    {
        $shirt = $this->shirt();
        $this->buy($shirt, 'M', 2);
        $order = ShopOrder::query()->sole();
        Setting::put('shop.notify_email', 'owner@example.com');
        StockMovement::creating(fn () => throw new RuntimeException('broken'));
        ShopOrderEvent::creating(fn () => throw new RuntimeException('broken'));
        try {
            app(ShopCheckout::class)->markPaid($order, 'test-1');
        } finally {
            StockMovement::flushEventListeners();
            ShopOrderEvent::flushEventListeners();
        }
        $this->assertTrue($order->refresh()->isPaid());
        $this->assertSame(['M' => 3, 'XL' => 3], $shirt->refresh()->options);
        Mail::assertSent(ShopReceipt::class, 1);
        Mail::assertSent(ShopOrderAlert::class, 1);
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame(['M', 'correction', 5, 3], $this->movements($shirt)[2], 'the night check finds what was not written');
    }

    /**
     * Two real database sessions (no mock): while buyer B's payment waits for the shirt, buyer A's is recorded. B must
     * see A's numbers in the history and not the ones from before. innodb_snapshot_isolation is off, as on the live site.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function test_two_payments_at_the_same_moment_keep_a_true_history(bool $known): void
    {
        $default = DB::getDefaultConnection();
        if (! in_array(DB::connection()->getDriverName(), ['mariadb', 'mysql'], true)) {
            $this->markTestSkipped('Needs two sessions on MariaDB (run with phpunit.mariadb.xml).');
        }
        config(['database.connections.pay_a' => config('database.connections.'.$default), 'database.connections.pay_b' => config('database.connections.'.$default)]);
        $ids = [];
        $shirtId = null;
        try {
            if (DB::connection('pay_b')->selectOne("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'") !== null) {
                DB::connection('pay_b')->statement('SET SESSION innodb_snapshot_isolation = OFF');
            }
            DB::setDefaultConnection('pay_a');
            $shirt = Product::query()->create(['name' => 'Two buyers', 'slug' => 'two-buyers', 'type' => 'clothing', 'price_minor' => 1, 'currency' => 'NGN', 'options' => ['M' => 5], 'published' => true]);
            $shirtId = $shirt->id;
            if ($known) {
                app(Stock::class)->record($shirt, 'owner');
            }
            foreach ([2, 1] as $quantity) {
                $order = ShopOrder::query()->create(['uuid' => (string) Str::uuid(), 'currency' => 'NGN', 'items_minor' => 1, 'amount_minor' => 1, 'email' => 'x@example.com', 'email_hash' => str_repeat('a', 64), 'provider' => 'free']);
                $order->items()->create(['product_id' => $shirt->id, 'name' => 'Two buyers', 'option' => 'M', 'quantity' => $quantity, 'unit_minor' => 1]);
                $ids[] = $order->id;
            }
            DB::setDefaultConnection('pay_b');
            $done = false;
            DB::connection('pay_b')->beforeExecuting(function (string $query) use (&$done, $ids): void {
                if (! $done && str_contains($query, 'from `products`') && str_contains($query, 'for update')) {
                    $done = true;
                    DB::setDefaultConnection('pay_a');
                    app(ShopCheckout::class)->markPaid(ShopOrder::query()->findOrFail($ids[0]), 'a');
                    DB::setDefaultConnection('pay_b');
                }
            });
            app(ShopCheckout::class)->markPaid(ShopOrder::query()->findOrFail($ids[1]), 'b');
            $this->assertTrue($done);
            $this->assertSame([['M', 'opening', null, 5], ['M', 'sale', 5, 3], ['M', 'sale', 3, 2]], $this->movements(Product::query()->findOrFail($shirtId)));
        } finally {
            DB::setDefaultConnection('pay_a');
            if (DB::connection('pay_b')->transactionLevel() > 0) {
                DB::connection('pay_b')->rollBack();
            }
            // Committed outside this test's own transaction: removed again.
            ShopOrder::query()->whereKey($ids)->delete();
            Product::query()->whereKey($shirtId)->delete();
            DB::setDefaultConnection($default);
            DB::purge('pay_a');
            DB::purge('pay_b');
        }
    }

    public function test_a_free_order_that_stuck_is_finished_by_the_next_press(): void
    {
        $gift = $this->shirt(['name' => 'Gift', 'prices' => ['NGN' => '0']]);
        Setting::put('shop.delivery', ['home' => ['NGN' => 0], 'abroad' => []]);
        ShopOrder::updating(fn () => throw new RuntimeException('broken'));
        try {
            $this->buy($gift, 'M')->assertServerError();
        } finally {
            ShopOrder::flushEventListeners();
        }
        $this->assertSame('pending', ShopOrder::query()->sole()->status);
        $this->travel(10)->minutes();
        $this->pay()->assertRedirect(route('shop.order', ShopOrder::query()->sole()->uuid));
        $this->assertTrue(ShopOrder::query()->sole()->isPaid());
    }

    public function test_an_order_whose_payment_page_never_opened_is_not_used_again(): void
    {
        Http::fake(['*/transaction/initialize' => Http::response(['status' => false], 500)]);
        $first = $this->buy($this->shirt(), 'M')->headers->get('Location');
        $this->get('/shop/pay/'.basename((string) $first))->assertSessionHas('payment');
        $this->assertNotSame($first, $this->pay()->headers->get('Location'), 'Paystack may know the first number already and refuse it');
    }

    public function test_a_parcel_is_not_called_sent_when_the_order_was_just_refunded(): void
    {
        $this->buy($this->shirt(), 'M');
        $order = ShopOrder::query()->sole();
        $shop = app(ShopCheckout::class);
        $shop->markPaid($order, 'test-1');
        $old = ShopOrder::query()->sole();
        $shop->markRefunded($order, null);
        $this->assertNull($shop->markSent($old, 'X'));
        Mail::assertNotSent(ShopOrderSent::class);
    }

    public function test_every_change_of_stock_is_kept_with_its_reason(): void
    {
        $shirt = $this->shirt();
        $this->assertSame([['M', 'opening', null, 5], ['XL', 'opening', null, 3]], $this->movements($shirt));

        $this->buy($shirt, 'M', 2);
        $order = ShopOrder::query()->sole();
        app(ShopCheckout::class)->markPaid($order, 'test-1');
        app(ShopCheckout::class)->markPaid($order, 'test-1');
        $sale = $shirt->movements()->where('reason', 'sale')->sole();
        $this->assertSame(['M', 5, 3, $order->id, null], [$sale->option, $sale->before, $sale->after, $sale->order_id, $sale->user_id]);

        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put(route('admin.shop.update', $shirt), $this->form(['sizes' => 'M: 10', 'sizes_were' => 'M: 3']))->assertSessionHasNoErrors();
        $this->assertSame([['M', 'owner', 3, 10], ['XL', 'removed', 3, 0]], array_slice($this->movements($shirt), 3));
        $this->assertSame($owner->id, $shirt->movements()->where('reason', 'owner')->sole()->user_id);
        $this->assertFalse($shirt->variants()->where('option', 'XL')->sole()->active);
        $this->signIn($owner)->put(route('admin.shop.update', $shirt), $this->form(['sizes' => 'M: 10', 'sizes_were' => 'M: 10']));
        $this->assertCount(5, $this->movements($shirt), 'saving without a change adds nothing');
        $this->signIn($owner)->get(route('admin.shop.edit', $shirt))->assertOk()->assertSee('TNM-001-M')->assertSeeInOrder(['Stock history', 'You changed it', 'Sold']);
    }

    public function test_a_number_changed_outside_the_shop_is_found_at_night(): void
    {
        $shirt = $this->shirt();
        Product::query()->whereKey($shirt->id)->toBase()->update(['options' => json_encode(['M' => 1, 'XL' => 3])]);
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame(['M', 'correction', 5, 1], $this->movements($shirt)[2]);
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertCount(3, $this->movements($shirt));
    }

    public function test_stock_history_cannot_be_changed(): void
    {
        $movement = $this->shirt()->movements()->firstOrFail();
        $this->expectException(\LogicException::class);
        $movement->update(['after' => 99]);
    }

    public function test_an_order_keeps_the_name_price_and_code_of_that_day(): void
    {
        $shirt = $this->shirt();
        $this->buy($shirt, 'XL');
        $order = ShopOrder::query()->sole();
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.update', $shirt), $this->form(['name' => 'New name', 'sku' => 'NEW-1', 'prices' => ['NGN' => '9999'], 'sizes_were' => "M: 5\nXL: 3"]))->assertSessionHasNoErrors();
        $item = $order->refresh()->items()->sole();
        $this->assertSame(['Example shirt', 850000, 'TNM-001-XL', 1050000], [$item->name, $item->unit_minor, $item->sku, $order->amount_minor]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertOk()->assertSee('TNM-001-XL');
    }

    public function test_an_order_keeps_its_history_without_the_buyers_details(): void
    {
        $shirt = $this->shirt();
        $this->buy($shirt, 'M', 5);
        $order = ShopOrder::query()->sole();
        $shirt->update(['options' => ['M' => 4, 'XL' => 3]]);
        $shop = app(ShopCheckout::class);
        $shop->markPaid($order, 'test-1');
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.shop.order.sent', $order), ['tracking' => 'AB123']);
        $this->signIn($owner)->post(route('admin.shop.order.sent', $order), ['tracking' => 'AB124']);
        $this->signIn($owner)->post(route('admin.shop.order.refunded', $order));
        $this->signIn($owner)->post(route('admin.shop.order.refunded', $order));
        $this->assertSame(['placed', 'paid', 'short', 'receipt', 'sent', 'tracking', 'refunded'], $order->events()->pluck('event')->all());
        $this->assertSame($owner->id, $order->events()->where('event', 'refunded')->sole()->user_id);
        $this->assertStringNotContainsString('ada@example.com', (string) json_encode($order->events()->get()));
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertSeeInOrder(['History', 'Order placed', 'Paid', 'Not enough left', 'Receipt emailed', 'Parcel sent', 'Tracking changed', 'Refund recorded']);
    }

    public function test_a_refunded_order_is_never_sent_or_paid_again(): void
    {
        $this->buy($this->shirt(), 'M');
        $order = ShopOrder::query()->sole();
        $shop = app(ShopCheckout::class);
        $this->assertFalse($shop->markRefunded($order, null), 'an unpaid order has nothing to refund');
        $shop->markPaid($order, 'test-1');
        $this->assertTrue($shop->markRefunded($order, null));
        $this->assertNull($shop->markSent($order, 'X'));
        $shop->markPaid($order, 'test-2');
        $this->assertSame('refunded', $order->refresh()->status);
    }

    public function test_pressing_continue_twice_makes_one_order(): void
    {
        $shirt = $this->shirt();
        $first = $this->buy($shirt, 'M')->headers->get('Location');
        $this->assertSame($first, $this->pay()->headers->get('Location'));
        $this->assertSame(1, ShopOrder::query()->count());
        $this->pay(['street' => '2 Other Street']);
        $this->assertSame(2, ShopOrder::query()->count(), 'another address is another order');
    }

    public function test_another_visitor_never_gets_someone_elses_order(): void
    {
        $shirt = $this->shirt();
        $first = $this->buy($shirt, 'M')->headers->get('Location');
        Auth::logout();
        $this->flushSession();
        $this->assertNotSame($first, $this->buy($shirt, 'M')->headers->get('Location'));
    }

    public function test_the_owner_can_stop_new_orders_and_start_them_again(): void
    {
        $shirt = $this->shirt();
        $paying = $this->buy($shirt, 'M')->headers->get('Location');
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop'))->assertOk()->assertSee('Take new orders');
        $this->signIn($owner)->put(route('admin.shop.switches'), ['switches' => ['orders' => '0']])->assertRedirect(route('admin.shop'));
        $this->get('/shop/example-shirt')->assertOk()->assertSee('Available soon')->assertDontSee('Add to cart');
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M'])->assertSessionHasErrors('product');
        $this->pay()->assertSessionHasErrors('cart');
        $this->get((string) $paying)->assertOk()->assertSee('Pay ₦10,500');
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.switch_changed']);
        $this->signIn($owner)->put(route('admin.shop.switches'), ['switches' => ['orders' => '1']]);
        $this->get('/shop/example-shirt')->assertSee('Add to cart');
        $this->signIn($owner)->put(route('admin.shop.switches'), ['switches' => ['unknown' => '1']])->assertSessionHasErrors('switches');
    }

    public function test_only_people_who_run_the_shop_may_use_its_switches(): void
    {
        $this->signIn($this->staff(Role::Editor))->put(route('admin.shop.switches'), ['switches' => ['orders' => '0']])->assertForbidden();
        $this->assertTrue(ShopSwitch::Orders->isOn());
    }

    public function test_opening_the_payment_page_is_in_the_history(): void
    {
        Http::fake(['*/transaction/initialize' => Http::sequence()->push(['status' => false], 500)->push(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'reference' => 'x']])]);
        $this->buy($this->shirt(), 'M');
        $order = ShopOrder::query()->sole();
        $this->get('/shop/pay/'.$order->uuid)->assertRedirect('/shop/order/'.$order->uuid);
        $this->assertSame(['placed', 'pay_failed'], $order->events()->pluck('event')->all());
        $this->get('/shop/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');
        $this->get('/shop/pay/'.$order->uuid);
        $this->assertSame(['placed', 'pay_failed', 'pay_opened'], $order->events()->pluck('event')->all());
    }

    public function test_readers_still_get_the_news_when_the_shop_is_broken(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking tables away would end the test database transaction here.');
        }
        $story = $this->article($this->staff(), attributes: ['status' => 'published', 'publish_at' => now()->subHour()]);
        $this->shirt();
        app(ContentCache::class)->bump();
        $this->get('/')->assertOk();
        // The worst case: the shop was open a moment ago and its tables are gone, so every question to them fails.
        Schema::disableForeignKeyConstraints();
        foreach (['shipment_events', 'shipment_items', 'shipments', 'product_parcels', 'stock_holds', 'stocktake_lines', 'supplier_products', 'stock_levels', 'stock_movements', 'purchase_lines', 'product_variants', 'shop_order_events', 'shop_order_items', 'shop_orders', 'products'] as $table) {
            Schema::drop($table);
        }
        app(ContentCache::class)->bump();
        foreach (['/', $story->url(), '/sitemap.xml', '/feed.xml'] as $page) {
            $this->assertSame(200, $this->get($page)->getStatusCode(), $page);
        }
    }

    public function test_the_shop_still_works_before_the_new_tables_are_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking tables away would end the test database transaction here.');
        }
        (require database_path('migrations/2026_12_24_000300_shop_codes_and_history.php'))->down();
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        $this->assertFalse(Stock::ready());
        $shirt = $this->shirt(['sku' => '']);
        $this->buy($shirt, 'M');
        $order = ShopOrder::query()->sole();
        app(ShopCheckout::class)->markPaid($order, 'test-1');
        $this->assertSame(['M' => 4, 'XL' => 3], $shirt->refresh()->options);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertOk();
        $this->signIn($owner)->get(route('admin.shop.edit', $shirt))->assertOk();
        $this->assertTrue(app(ShopCheckout::class)->markRefunded($order, $owner));
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
    }
}
