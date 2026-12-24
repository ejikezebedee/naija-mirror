<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\StockMovement;
use App\Services\Shop\ShopCheckout;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Commerce milestone 08: two people never pay for the same last piece, and what is owed to a buyer is kept for them. */
class StockHoldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 0], 'abroad' => ['NGN' => 0]]);
        Http::preventStrayRequests();
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc', 'reference' => 'x']])]);
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'sku' => 'TNM-001', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 1, 'L' => 5], 'published' => true]);
    }

    /** Another person: nothing of the browser before is kept. */
    private function someoneElse(): void
    {
        $this->flushSession();
    }

    private function add(Product $product, string $size = 'M', int $quantity = 1): TestResponse
    {
        return $this->post('/cart', ['product' => $product->id, 'option' => $size, 'quantity' => $quantity]);
    }

    private function order(string $email = 'ada@example.com'): ShopOrder
    {
        $this->post('/cart/checkout', ['currency' => 'NGN', 'email' => $email, 'name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800 000 0000'])->assertSessionHasNoErrors();

        return ShopOrder::query()->latest('id')->firstOrFail();
    }

    private function buy(Product $product, string $size = 'M', int $quantity = 1, string $email = 'ada@example.com'): ShopOrder
    {
        $this->add($product, $size, $quantity)->assertSessionHasNoErrors();

        return $this->order($email);
    }

    private function pay(ShopOrder $order): TestResponse
    {
        return $this->get(route('shop.pay', $order->uuid));
    }

    private function paid(ShopOrder $order): ShopOrder
    {
        app(ShopCheckout::class)->markPaid($order, 'test-'.$order->id);

        return $order->refresh();
    }

    public function test_while_one_buyer_pays_nobody_else_gets_to_pay_for_the_last_one(): void
    {
        $shirt = $this->shirt();
        $second = $this->buy($shirt, email: 'bola@example.com');
        $this->someoneElse();
        $first = $this->buy($shirt);
        $this->pay($first)->assertRedirect('https://checkout.paystack.com/abc');
        $this->someoneElse();
        $this->pay($second)->assertRedirect(route('shop.order', $second->uuid))->assertSessionHas('payment', fn (string $said) => str_contains($said, 'paying for the last one'));
        $this->assertNull($second->refresh()->checkout_url);

        $this->someoneElse();
        $this->add($shirt)->assertSessionHasErrors(['quantity' => 'Someone is paying for the last one now. Try again in half an hour.']);
        $this->add($shirt, 'L')->assertSessionHasNoErrors();

        $this->assertFalse($this->paid($first)->oversold);
        $this->assertSame(0, $shirt->refresh()->options['M']);
        $this->assertSame(0, DB::table('stock_holds')->where('order_id', $first->id)->count());
        $this->pay($second)->assertSessionHas('payment', fn (string $said) => str_contains($said, 'no longer available'));
    }

    public function test_a_hold_ends_by_itself(): void
    {
        $shirt = $this->shirt();
        $first = $this->buy($shirt);
        $this->pay($first);
        $this->someoneElse();
        $this->travel(31)->minutes();
        $second = $this->buy($shirt, email: 'bola@example.com');
        $this->pay($second)->assertRedirect('https://checkout.paystack.com/abc');
        $this->artisan('shop:reconcile')->run();
        $this->assertSame([$second->id], DB::table('stock_holds')->pluck('order_id')->all());
    }

    public function test_who_pays_too_late_waits_and_the_one_who_holds_the_piece_gets_it(): void
    {
        $shirt = $this->shirt();
        $late = $this->buy($shirt);
        $this->pay($late);
        $this->someoneElse();
        $this->travel(31)->minutes();
        $holder = $this->buy($shirt, email: 'bola@example.com');
        $this->pay($holder);

        $this->assertTrue($this->paid($late)->oversold);
        $this->assertSame(1, $late->items()->sole()->owed);
        $this->assertSame(1, $shirt->refresh()->options['M'], 'kept for the holder');
        $this->assertFalse($this->paid($holder)->oversold);
        $this->assertSame(0, $shirt->refresh()->options['M']);
    }

    public function test_a_new_piece_goes_to_whoever_already_paid(): void
    {
        $shirt = $this->shirt();
        $order = $this->buy($shirt);
        $shirt->update(['options' => ['M' => 0, 'L' => 5]]);
        $this->paid($order);
        $shirt->refresh()->update(['options' => ['M' => 1, 'L' => 5]]);
        $this->someoneElse();
        $this->add($shirt)->assertSessionHasErrors('quantity');
        $this->get('/shop/example-shirt')->assertSee('M (sold out)');

        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.order.sent', $order), [])->assertSessionHasNoErrors();
        $this->assertSame(0, $shirt->refresh()->options['M']);
        $this->assertSame(0, $order->items()->sole()->owed);
        $this->assertSame('owed', StockMovement::query()->latest('id')->first()->reason);
        $this->post(route('admin.shop.order.sent', $order), ['tracking' => 'AB1'])->assertSessionHasNoErrors();
        $this->assertSame(0, $shirt->refresh()->options['M']);
    }

    public function test_only_part_of_an_order_can_be_owed(): void
    {
        $shirt = $this->shirt();
        $order = $this->buy($shirt, 'L', 5);
        $shirt->update(['options' => ['M' => 1, 'L' => 2]]);
        $this->paid($order);
        $this->assertSame([3, 0], [$order->items()->sole()->owed, $shirt->refresh()->options['L']]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertOk()->assertSee('3 more are needed');
    }

    public function test_the_same_buyer_is_never_stopped_by_their_own_hold(): void
    {
        $shirt = $this->shirt();
        $first = $this->buy($shirt);
        $this->pay($first);
        $this->add($shirt)->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('Example shirt');
        $again = $this->order('ada@example.org');
        $this->assertNotSame($first->id, $again->id);
        $this->pay($again)->assertRedirect('https://checkout.paystack.com/abc');
        $this->assertSame([$again->id], DB::table('stock_holds')->pluck('order_id')->all());
    }

    public function test_an_order_that_cannot_be_paid_does_not_free_the_pieces_of_the_one_before(): void
    {
        $shirt = $this->shirt();
        $first = $this->buy($shirt);
        $this->pay($first);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'L', 'quantity' => 5])->assertSessionHasNoErrors();
        $second = $this->order('ada@example.org');
        $shirt->refresh()->update(['options' => ['M' => 1, 'L' => 0]]);
        $this->pay($second)->assertRedirect(route('shop.order', $second->uuid));
        $this->assertSame([$first->id], DB::table('stock_holds')->pluck('order_id')->all());
    }

    public function test_the_owner_can_switch_holding_off(): void
    {
        Setting::put(ShopSwitch::Holds->key(), false);
        $shirt = $this->shirt();
        $this->pay($this->buy($shirt));
        $this->assertSame(0, DB::table('stock_holds')->count());
        $this->someoneElse();
        $this->add($shirt)->assertSessionHasNoErrors();
    }

    public function test_a_preorder_says_so_everywhere_and_stops_at_the_owners_number(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 1, 'L' => 0], 'later' => ['kind' => 'preorder', 'note' => 'We send it in the first week of March.', 'most' => 3]]);
        $this->get('/shop/example-shirt')->assertOk()->assertSee('L (preorder)')->assertSee('L: preorder.')->assertSee('We send it in the first week of March.');
        $this->add($shirt, 'L', 4)->assertSessionHasErrors('quantity');
        $this->add($shirt, 'L', 2)->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('Preorder')->assertSee('We send it in the first week of March.')->assertSee('You pay now');
        $order = $this->order();
        $this->get(route('shop.order', $order->uuid))->assertSee('We send it in the first week of March.');
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        $this->someoneElse();
        $this->add($shirt, 'L', 2)->assertSessionHasErrors('quantity');
        $this->paid($order);
        $this->assertFalse($order->oversold, 'the buyer knew');
        $this->assertSame(2, $order->items()->sole()->owed);
        $this->add($shirt, 'L', 1)->assertSessionHasNoErrors();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1])->assertSessionHasNoErrors();

        // The owner's words may change; this buyer keeps the ones they read.
        $shirt->update(['later' => ['kind' => 'preorder', 'note' => 'In June.', 'most' => 3]]);
        $this->get(route('shop.order', $order->uuid))->assertSee('first week of March')->assertDontSee('In June');
    }

    public function test_nobody_pays_for_a_later_piece_without_having_read_it(): void
    {
        $shirt = $this->shirt();
        $order = $this->buy($shirt);
        $shirt->update(['options' => ['M' => 0, 'L' => 5], 'later' => ['kind' => 'backorder', 'note' => 'About three weeks.', 'most' => 5]]);
        $this->pay($order)->assertRedirect(route('shop.order', $order->uuid));
        $this->assertNull($order->refresh()->checkout_url);
    }

    public function test_the_switch_ends_all_preorders(): void
    {
        $this->shirt(['options' => ['M' => 0], 'later' => ['kind' => 'backorder', 'note' => 'About three weeks.', 'most' => 5]]);
        $this->get('/shop/example-shirt')->assertSee('M (sent later)');
        Setting::put(ShopSwitch::Later->key(), false);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/shop/example-shirt')->assertSee('Sold out')->assertDontSee('About three weeks.');
    }

    public function test_a_refund_can_put_the_pieces_back(): void
    {
        $shirt = $this->shirt();
        $order = $this->paid($this->buy($shirt, 'L', 2));
        $this->someoneElse();
        $other = $this->paid($this->buy($shirt, 'L', 2, 'bola@example.com'));
        $this->assertSame(1, $shirt->refresh()->options['L']);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.order.refunded', $order), ['put_back' => '1'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.refunded', $order), ['put_back' => '1']);
        $this->assertSame(3, $shirt->refresh()->options['L']);
        $this->post(route('admin.shop.order.refunded', $other), []);
        $this->assertSame(3, $shirt->refresh()->options['L']);
    }

    public function test_the_shop_works_before_the_stock_books_tables_are_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking tables away would end the test database transaction here.');
        }
        (require database_path('migrations/2026_12_24_000700_stock_and_purchases.php'))->down();
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        $asked = [];
        DB::listen(function ($query) use (&$asked): void {
            if (preg_match('/stock_holds|stock_places|stock_levels|"?(owed|later|later_note|low_at|shelf|damaged|lot|form|to_place_id)"|purchase|supplier|stocktake/', $query->sql) && ! preg_match('/sqlite_master|pragma/', $query->sql)) {
                $asked[] = $query->sql;
            }
        });
        $shirt = $this->shirt();
        foreach (['/shop', '/shop/example-shirt'] as $page) {
            $this->get($page)->assertOk();
        }
        $order = $this->buy($shirt);
        $this->get('/cart')->assertOk();
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        $this->paid($order);
        $this->assertSame(0, $shirt->refresh()->options['M']);
        $this->get(route('shop.order', $order->uuid))->assertOk();
        $this->artisan('shop:reconcile', ['--all' => true])->run();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertOk();
        foreach ([route('admin.shop'), route('admin.shop.figures'), route('admin.shop.edit', $shirt)] as $page) {
            $this->get($page)->assertOk();
        }
        $this->get(route('admin.shop.stock'))->assertNotFound();
        $this->post(route('admin.shop.order.sent', $order), [])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.refunded', $order), [])->assertSessionHasNoErrors();
        $this->assertSame([], $asked);
    }

    public function test_the_news_stays_up_when_the_shop_cannot_say_what_is_owed(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking tables away would end the test database transaction here.');
        }
        $this->shirt();
        $this->get('/')->assertOk()->assertSee('Example shirt');
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        \Illuminate\Support\Facades\Schema::drop('shop_order_items');
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/')->assertOk();
    }

    public function test_a_list_of_products_does_not_ask_for_each_what_is_owed(): void
    {
        foreach (range(1, 6) as $n) {
            $this->shirt(['slug' => 'shirt-'.$n, 'sku' => null]);
        }
        $asked = 0;
        DB::listen(function ($query) use (&$asked): void {
            $asked += str_contains($query->sql, 'shop_order_items') ? 1 : 0;
        });
        $this->get('/shop')->assertOk();
        // The list, and the newest product in the menu.
        $this->assertLessThanOrEqual(2, $asked);
    }

    public function test_one_visitor_cannot_keep_the_whole_shop(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 100, 'L' => 5]]);
        foreach (range(1, 7) as $n) {
            $this->someoneElse();
            $order = $this->buy($shirt, 'M', 10, "a{$n}@example.com");
            // Past the limit people still pay, only nothing is kept for them.
            $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        }
        $this->assertSame(ShopCheckout::HOLDS_PER_VISITOR, DB::table('stock_holds')->count());
    }

    public function test_a_browser_that_looks_ahead_holds_nothing(): void
    {
        $order = $this->buy($this->shirt());
        $this->get(route('shop.pay', $order->uuid), ['Sec-Purpose' => 'prefetch'])->assertStatus(503);
        $this->assertSame(0, DB::table('stock_holds')->count());
    }

    public function test_who_waits_is_told(): void
    {
        $shirt = $this->shirt();
        $first = $this->buy($shirt);
        $this->someoneElse();
        $second = $this->buy($shirt, email: 'bola@example.com');
        $this->paid($first);
        $this->paid($second);
        $this->get(route('shop.order', $first->uuid))->assertDontSee('waits for new stock');
        $this->get(route('shop.order', $second->uuid))->assertSee('waits for new stock');
        $this->assertStringContainsString('waits for new stock', (new \App\Mail\ShopReceipt($second))->render());
    }

    public function test_a_failure_while_holding_is_told_in_words(): void
    {
        $order = $this->buy($this->shirt());
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'insert into') && str_contains($query->sql, 'stock_holds')) {
                throw new \RuntimeException('deadlock');
            }
        });
        $this->pay($order)->assertRedirect(route('shop.order', $order->uuid))->assertSessionHas('payment');
    }
}
