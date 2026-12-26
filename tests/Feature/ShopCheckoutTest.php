<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Shop\ShopCheckout;
use App\Support\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The shop's own cart, checkout, downloads and orders. SIMULATION: Paystack's answers are Http::fake in the shape of its
 * published samples; this proves our side, not that a real payment works.
 */
class ShopCheckoutTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, mixed>> */
    private array $payments = [];

    private bool $paystackDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example', 'membership.paystack.webhook_secret' => null]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $ok = fn (array $data) => Http::response(['status' => true, 'data' => $data]);

            return match (true) {
                $this->paystackDown => Http::response(['status' => false], 500),
                $path === '/transaction/initialize' => $ok(['authorization_url' => 'https://checkout.paystack.com/abc', 'reference' => $request['reference']]),
                str_starts_with($path, '/transaction/verify/') && isset($this->payments[basename($path)]) => $ok($this->payments[basename($path)]),
                default => Http::response(['status' => false], 404),
            };
        });
    }

    private function song(array $with = []): Product
    {
        Storage::disk('local')->put('shop-files/a/song.mp3', 'MUSIC');

        return Product::query()->create($with + ['name' => 'Mirror song', 'slug' => 'mirror-song', 'type' => 'music', 'price_minor' => 500, 'currency' => 'USD',
            'other_prices' => ['EUR' => 450, 'NGN' => 300000], 'file_path' => 'shop-files/a/song.mp3', 'file_name' => 'song.mp3', 'file_size' => 5, 'published' => true]);
    }

    private function shirt(array $with = []): Product
    {
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000, 'USD' => 200], 'abroad' => ['NGN' => 2500000, 'USD' => 2500]]);

        return Product::query()->create($with + ['name' => 'Mirror shirt', 'slug' => 'mirror-shirt', 'type' => 'clothing', 'price_minor' => 1500, 'currency' => 'USD',
            'other_prices' => ['EUR' => 1400, 'NGN' => 850000], 'options' => ['M' => 2, 'L' => null], 'published' => true]);
    }

    private function add(Product $product, array $with = []): TestResponse
    {
        return $this->post('/cart', $with + ['product' => $product->id]);
    }

    private function checkout(array $with = []): TestResponse
    {
        return $this->post('/cart/checkout', $with + ['currency' => 'NGN', 'email' => 'Ada@example.com', 'downloads' => \App\Support\DownloadWish::mark('en')]);
    }

    private function address(array $with = []): array
    {
        return $with + ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => 'Enugu', 'postcode' => '', 'phone' => '+234 800 000 0000'];
    }

    private function order(): ShopOrder
    {
        return ShopOrder::query()->latest('id')->firstOrFail();
    }

    private function pays(ShopOrder $order, array $with = []): void
    {
        $reference = 'nms-'.$order->uuid;
        $this->payments[$reference] = $with + ['reference' => $reference, 'status' => 'success', 'amount' => $order->amount_minor, 'requested_amount' => $order->amount_minor, 'currency' => $order->currency];
    }

    public function test_a_song_is_bought_in_naira_and_downloaded_only_after_paystack_confirms(): void
    {
        $song = $this->song();
        $this->get('/shop/mirror-song')->assertOk()->assertSee('Add to cart')->assertSee('₦3,000')->assertDontSee('song.mp3');
        $this->add($song)->assertRedirect('/cart');
        $this->get('/cart')->assertOk()->assertSee('Mirror song')->assertDontSee('name="street"', false);
        $this->checkout()->assertSessionHasNoErrors();
        $order = $this->order();
        $this->assertSame([300000, 'NGN', 'pending'], [$order->amount_minor, $order->currency, $order->status]);
        $item = $order->items()->sole();

        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('Pay ₦3,000')->assertDontSee('Download');
        $this->get("/shop/download/{$order->uuid}/{$item->id}")->assertNotFound();
        $this->get('/shop/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');
        $this->get('/shop/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');
        $sent = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/transaction/initialize'))->values();
        $this->assertCount(1, $sent, 'one order, one transaction');
        $this->assertSame(['ada@example.com', 300000, 'NGN', 'nms-'.$order->uuid], array_map(fn ($k) => $sent[0][0][$k], ['email', 'amount', 'currency', 'reference']));

        $this->get('/shop/paid/'.$order->uuid)->assertRedirect('/shop/order/'.$order->uuid)->assertSessionHas('payment');
        $this->assertFalse($order->refresh()->isPaid());

        $this->pays($order);
        $this->get('/shop/paid/'.$order->uuid)->assertRedirect('/shop/order/'.$order->uuid);
        $this->get('/shop/order/'.$order->uuid)->assertSee('Download')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('MUSIC', $this->get("/shop/download/{$order->uuid}/{$item->id}")->assertOk()->assertDownload('song.mp3')->getFile()->getContent());
        Mail::assertSent(ShopReceipt::class, fn ($mail) => $mail->hasTo('Ada@example.com') && str_contains($mail->render(), "/shop/order/{$order->uuid}"));
        app(ShopCheckout::class)->confirm($order);
        Mail::assertSent(ShopReceipt::class, 1);
    }

    public function test_a_payment_of_another_amount_or_currency_does_not_count(): void
    {
        $this->add($this->song());
        $this->checkout();
        $order = $this->order();
        foreach ([['amount' => 100, 'requested_amount' => 100], ['currency' => 'USD'], ['status' => 'abandoned']] as $wrong) {
            $this->pays($order, $wrong);
            $this->get('/shop/paid/'.$order->uuid)->assertRedirect();
            $this->assertFalse($order->refresh()->isPaid());
        }
    }

    public function test_the_signed_notice_from_paystack_pays_the_order(): void
    {
        $this->add($this->song());
        $this->checkout();
        $order = $this->order();
        $this->pays($order);
        $body = (string) json_encode(['event' => 'charge.success', 'data' => ['reference' => 'nms-'.$order->uuid]]);
        $send = fn (string $signature) => $this->call('POST', '/notices/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body);
        $send('wrong')->assertStatus(401);
        $this->assertFalse($order->refresh()->isPaid());
        $send(hash_hmac('sha512', $body, 'sk_test_example'))->assertOk();
        $this->assertTrue($order->refresh()->isPaid());
    }

    public function test_buyers_choose_dollars_euros_or_naira_and_are_told_what_is_charged(): void
    {
        $song = $this->song();
        // Without dollars at Paystack everyone pays the owner's naira price.
        $this->assertSame('NGN', Shop::chargeCurrency('EUR', [$song]));
        Setting::put('membership.charge_usd', true);
        $this->get('/shop')->assertOk()->assertSee('$5')->assertSee('About €4.50')->assertSee('₦3,000');
        $this->add($song);
        $this->get('/cart')->assertSee('value="USD"', false)->assertSee('value="EUR"', false)->assertSee('value="NGN"', false);
        $this->checkout(['currency' => 'EUR']);
        $this->assertSame([500, 'USD'], [$this->order()->amount_minor, $this->order()->currency]);
        $this->get('/shop/order/'.$this->order()->uuid)->assertSee('US dollars');
        $this->add($song);
        $this->checkout(['currency' => 'GBP'])->assertSessionHasErrors('currency');
    }

    public function test_the_server_works_out_the_total_with_delivery_and_size(): void
    {
        $shirt = $this->shirt();
        $this->add($shirt)->assertSessionHasErrors('option');
        $this->add($shirt, ['option' => 'XXL'])->assertSessionHasErrors('option');
        $this->add($shirt, ['option' => 'M', 'quantity' => 3])->assertSessionHasErrors('quantity');
        $this->add($shirt, ['option' => 'M', 'quantity' => 2, 'price' => 1])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('name="street"', false)->assertSee('₦2,000');
        $this->checkout()->assertSessionHasErrors(['name', 'country', 'street', 'city', 'phone']);
        $this->checkout($this->address(['country' => 'XX']))->assertSessionHasErrors('country');
        $this->checkout($this->address())->assertSessionHasNoErrors();
        $order = $this->order();
        $this->assertSame([1700000, 200000, 1900000], [$order->items_minor, $order->delivery_minor, $order->amount_minor]);
        $this->assertStringNotContainsString('Example Street', (string) \DB::table('shop_orders')->value('delivery'));
        $this->get('/shop/order/'.$order->uuid)->assertDontSee('Example Street');

        $this->flushSession(); // unpaid: the cart is still full
        $this->add($shirt, ['option' => 'L']);
        $this->checkout($this->address(['country' => 'DE', 'postcode' => '10115']));
        $this->assertSame(850000 + 2500000, $this->order()->amount_minor);
    }

    public function test_stock_goes_down_once_and_a_shirt_sold_twice_is_flagged(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 1]]);
        $orders = [];
        foreach (['ada', 'bea'] as $buyer) {
            $this->flushSession();
            $this->add($shirt, ['option' => 'M']);
            $this->checkout($this->address(['email' => "{$buyer}@example.com"]));
            $orders[] = $this->order();
        }
        $service = app(ShopCheckout::class);
        $service->markPaid($orders[0], 'a');
        $service->markPaid($orders[0], 'a');
        $this->assertSame(['M' => 0], $shirt->refresh()->options);
        $this->assertFalse($orders[0]->refresh()->oversold);
        app(ContentCache::class)->bump();
        $this->get('/shop/mirror-shirt')->assertSee('Sold out')->assertDontSee('Add to cart');
        $this->get('/shop/pay/'.$orders[1]->uuid)->assertRedirect('/shop/order/'.$orders[1]->uuid);
        $service->markPaid($orders[1], 'b');
        $this->assertTrue($orders[1]->refresh()->oversold);
        $this->assertSame(['M' => 0], $shirt->refresh()->options);
    }

    public function test_nothing_is_sold_that_cannot_be_paid_or_delivered(): void
    {
        $song = $this->song(['file_path' => null]);
        $shirt = $this->shirt();
        Setting::put('shop.delivery', null);
        foreach ([$song, $shirt] as $product) {
            $this->get('/shop/'.$product->slug)->assertSee('Available soon')->assertDontSee('Add to cart');
            $this->add($product, ['option' => 'M'])->assertSessionHasErrors('product');
        }
        $song->update(['file_path' => 'shop-files/a/song.mp3']);
        config(['membership.gateway' => null]);
        app(ContentCache::class)->bump();
        $this->get('/shop/mirror-song')->assertSee('Available soon')->assertDontSee('Add to cart');
        $this->checkout()->assertSessionHasErrors('cart');
        $this->assertSame(0, ShopOrder::query()->count());
    }

    public function test_a_free_product_needs_no_payment(): void
    {
        config(['membership.gateway' => null]);
        $this->add($this->song(['price_minor' => 0, 'other_prices' => null]))->assertRedirect('/cart');
        $this->checkout(['currency' => 'USD'])->assertSessionHasNoErrors();
        $this->assertTrue($this->order()->isPaid());
        Mail::assertSent(ShopReceipt::class, 1);
    }

    public function test_the_shop_switch_closes_the_cart_but_not_paid_downloads(): void
    {
        $this->add($this->song());
        $this->checkout();
        $order = $this->order();
        app(ShopCheckout::class)->markPaid($order, 'a');
        Setting::put('features.shop', false);
        $this->get('/cart')->assertNotFound();
        $this->checkout()->assertNotFound();
        $this->get('/shop/order/'.$order->uuid)->assertOk();
        $this->get("/shop/download/{$order->uuid}/{$order->items()->sole()->id}")->assertOk();
    }

    public function test_the_owner_sets_every_price_and_uploads_the_file(): void
    {
        $owner = $this->staff(Role::Owner);
        $upload = $this->signIn($owner)->post(route('admin.shop.file'), ['upload_id' => (string) Str::uuid(), 'index' => 0, 'total' => 1, 'size' => 5, 'name' => 'My song.mp3',
            'chunk' => UploadedFile::fake()->createWithContent('part', 'MUSIC')], ['Accept' => 'application/json'])->assertOk();
        $form = ['name' => 'My song', 'type' => 'music', 'prices' => ['USD' => '4.99', 'EUR' => '', 'NGN' => '2500'], 'file_token' => $upload->json('token'), 'published' => '1'];
        $this->signIn($owner)->post(route('admin.shop.store'), $form)->assertSessionHasNoErrors()->assertRedirect(route('admin.shop'));
        $product = Product::query()->sole();
        $this->assertSame(['USD' => 499, 'NGN' => 250000], $product->prices(), 'an empty box stays empty: the site never makes up a price');
        $this->assertSame('MUSIC', Storage::disk('local')->get($product->file_path));
        $this->signIn($owner)->post(route('admin.shop.store'), ['prices' => ['USD' => '0', 'NGN' => '5']] + $form)->assertSessionHasErrors('prices');
        $this->signIn($owner)->post(route('admin.shop.store'), ['file_token' => (string) Str::uuid()] + $form)->assertSessionHasErrors('file_token');
        $this->signIn($owner)->post(route('admin.shop.file'), ['upload_id' => (string) Str::uuid(), 'index' => 0, 'total' => 1, 'size' => 5, 'name' => 'bad.php',
            'chunk' => UploadedFile::fake()->createWithContent('part', 'MUSIC')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->signIn($owner)->post(route('admin.shop.store'), ['name' => 'Shirt', 'type' => 'clothing', 'prices' => ['NGN' => '9000'], 'sizes' => "S\nM: 4\nL: 0", 'published' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['S' => null, 'M' => 4, 'L' => 0], Product::query()->latest('id')->firstOrFail()->options);
        $this->signIn($owner)->get(route('admin.shop'))->assertOk()->assertSee('delivery price');
        $this->signIn($owner)->get(route('admin.shop.edit', $product))->assertOk()->assertSee('4.99');
    }

    public function test_saving_an_old_form_does_not_bring_back_sold_stock(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 5]]);
        $form = ['name' => 'Mirror shirt', 'type' => 'clothing', 'prices' => ['NGN' => '9000'], 'sizes' => "M: 5\r\n", 'sizes_were' => 'M: 5', 'published' => '1'];
        $shirt->takeFromStock('M', 2);
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.update', $shirt), $form)->assertSessionHasNoErrors();
        $this->assertSame(['M' => 3], $shirt->refresh()->options);
        $this->put(route('admin.shop.update', $shirt), ['sizes' => 'M: 9'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['M' => 9], $shirt->refresh()->options);
        $shirt->update(['options' => null, 'stock' => 4]);
        $this->put(route('admin.shop.update', $shirt), ['sizes' => '', 'sizes_were' => '', 'stock' => '6', 'stock_was' => '6'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(4, $shirt->refresh()->stock);
    }

    public function test_changing_one_size_keeps_what_was_sold_of_the_others(): void
    {
        $shirt = $this->shirt(['options' => ['M' => 5, 'L' => 5]]);
        $form = ['name' => 'Mirror shirt', 'type' => 'clothing', 'prices' => ['NGN' => '9000'], 'sizes' => "M: 5\nL: 9", 'sizes_were' => "M: 5\nL: 5", 'published' => '1'];
        $shirt->takeFromStock('M', 2);
        $owner = $this->staff(Role::Owner);
        // A mistake elsewhere: the form comes back with what it was opened with, not with new numbers beside old text.
        $this->signIn($owner)->from(route('admin.shop.edit', $shirt))->put(route('admin.shop.update', $shirt), ['prices' => ['NGN' => '-1']] + $form)->assertSessionHasErrors('prices.NGN');
        $this->get(route('admin.shop.edit', $shirt))->assertOk()->assertSee("name=\"sizes_were\" value=\"M: 5\nL: 5\"", false);
        $this->put(route('admin.shop.update', $shirt), $form)->assertSessionHasNoErrors();
        $this->assertSame(['M' => 3, 'L' => 9], $shirt->refresh()->options);
    }

    public function test_sending_the_product_form_twice_never_loses_the_file(): void
    {
        $owner = $this->staff(Role::Owner);
        $token = $this->signIn($owner)->post(route('admin.shop.file'), ['upload_id' => (string) Str::uuid(), 'index' => 0, 'total' => 1, 'size' => 5, 'name' => 'My song.mp3',
            'chunk' => UploadedFile::fake()->createWithContent('part', 'MUSIC')], ['Accept' => 'application/json'])->json('token');
        $form = ['name' => 'My song', 'type' => 'music', 'prices' => ['NGN' => '2500'], 'file_token' => $token, 'published' => '1'];
        $this->post(route('admin.shop.store'), $form)->assertSessionHasNoErrors();
        $this->post(route('admin.shop.store'), $form)->assertSessionHasNoErrors();
        [$first, $second] = Product::query()->orderBy('id')->get()->all();
        $this->put(route('admin.shop.update', $first), $form)->assertSessionHasNoErrors();
        $this->delete(route('admin.shop.destroy', $second))->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($first->refresh()->file_path);
        $this->delete(route('admin.shop.destroy', $first));
        Storage::disk('local')->assertMissing($first->file_path);
    }

    public function test_a_payment_page_that_does_not_open_keeps_the_cart(): void
    {
        $this->add($this->song());
        $this->checkout(['email' => 'ada@gmail'])->assertSessionHasErrors('email');
        $this->paystackDown = true;
        $this->checkout();
        $this->get(route('shop.pay', $this->order()->uuid))->assertRedirect(route('shop.order', $this->order()->uuid));
        $this->get('/cart')->assertSee('Mirror song');
        $this->paystackDown = false;
        $this->get(route('shop.pay', $this->order()->uuid))->assertRedirect('https://checkout.paystack.com/abc');
        $this->get('/cart')->assertSee('Your cart is empty');
    }

    public function test_a_hidden_product_is_not_paid_for_any_more(): void
    {
        $song = $this->song();
        $this->add($song);
        $this->checkout();
        $song->update(['published' => false]);
        $this->get(route('shop.pay', $this->order()->uuid))->assertRedirect(route('shop.order', $this->order()->uuid))->assertSessionHas('payment');
    }

    public function test_enter_in_the_cart_updates_and_a_short_address_still_opens_for_the_owner(): void
    {
        $this->add($this->song());
        $this->add($this->shirt(), ['option' => 'M']);
        $html = $this->get('/cart')->getContent();
        $this->assertStringNotContainsString('name="remove"', Str::before(Str::after($html, 'action="'.route('shop.cart.update').'"'), '</button>'), 'the first button is what Enter presses');
        $this->checkout(array_diff_key($this->address(), ['region' => 1, 'postcode' => 1]))->assertSessionHasNoErrors();
        app(ShopCheckout::class)->markPaid($this->order(), 'nms-x');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $this->order()))->assertOk();
    }

    public function test_only_owner_and_administrator_see_buyers(): void
    {
        $this->add($this->song());
        $this->checkout();
        app(ShopCheckout::class)->markPaid($this->order(), 'nms-x');
        $this->signIn($this->staff(Role::CommercialManager))->get(route('admin.shop.orders'))->assertForbidden();
        $this->get(route('admin.shop.order', $this->order()))->assertForbidden();
        $this->put(route('admin.shop.settings'), [])->assertForbidden();
        $this->get(route('admin.shop'))->assertOk()->assertDontSee(route('admin.shop.orders'))->assertDontSee(route('admin.shop.settings'));
    }

    public function test_money_without_an_order_is_seen_and_a_paid_order_is_never_deleted_as_unpaid(): void
    {
        $this->add($this->song());
        $this->checkout();
        $order = $this->order();
        $this->get(route('shop.pay', $order->uuid));
        $this->pays($order);
        $this->travel(31)->days();
        app(ShopCheckout::class)->prune();
        $this->assertTrue($order->refresh()->isPaid());
        $this->expectException(\RuntimeException::class);
        app(ShopCheckout::class)->charged('nms-'.Str::uuid());
    }

    public function test_the_owner_sees_orders_sends_them_and_records_refunds(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->put(route('admin.shop.settings'), ['delivery' => ['home' => ['NGN' => '2000'], 'abroad' => ['NGN' => '']], 'notify' => 'owner@example.org', 'terms' => 'Sent within a week.'])->assertSessionHasNoErrors();
        $this->assertSame(['home' => ['NGN' => 200000], 'abroad' => []], Setting::get('shop.delivery'));
        $shirt = Product::query()->create(['name' => 'Mirror shirt', 'slug' => 'mirror-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'published' => true]);
        auth()->logout();
        $this->add($shirt);
        $this->get('/cart')->assertSee('Sent within a week.');
        $this->checkout($this->address(['country' => 'DE']))->assertSessionHasErrors('country');
        $this->checkout($this->address())->assertSessionHasNoErrors();
        $order = $this->order();
        app(ShopCheckout::class)->markPaid($order, 'a');
        Mail::assertSent(ShopOrderAlert::class, fn ($mail) => $mail->hasTo('owner@example.org') && ! str_contains($mail->render(), 'Ada'));

        $this->signIn($owner)->get(route('admin.shop.orders'))->assertOk()->assertSee('To send')->assertSee('₦10,500');
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertOk()->assertSee('1 Example Street')->assertSee('Ada Obi');
        $this->signIn($owner)->post(route('admin.shop.order.sent', $order), ['tracking' => 'GIG 12345'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.shop.order.sent', $order), ['tracking' => 'GIG 12345']);
        Mail::assertSent(ShopOrderSent::class, 1);
        $this->get('/shop/order/'.$order->uuid)->assertSee('GIG 12345');
        $this->signIn($owner)->delete(route('admin.shop.destroy', $shirt))->assertSessionHasErrors('product');
        $this->signIn($owner)->post(route('admin.shop.order.refunded', $order));
        $this->assertSame(ShopOrder::REFUNDED, $order->refresh()->status);
        $this->signIn($this->staff(Role::Author))->get(route('admin.shop.order', $order))->assertForbidden();
        $this->signIn($this->staff(Role::Author))->get(route('admin.shop.orders'))->assertForbidden();
    }

    public function test_a_lost_notice_is_found_and_old_details_are_deleted(): void
    {
        $this->add($this->shirt(), ['option' => 'L']);
        $this->checkout($this->address());
        $order = $this->order();
        $this->get('/shop/pay/'.$order->uuid);
        $this->pays($order);
        $this->travel(10)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertTrue($order->refresh()->isPaid());

        $this->add($this->song());
        $this->checkout();
        $this->travel(31)->days();
        $this->artisan('shop:reconcile --all')->assertSuccessful();
        $this->assertSame(1, ShopOrder::query()->count());
        $this->travel(13)->months();
        $this->artisan('shop:reconcile --all')->assertSuccessful();
        $this->assertNull($order->refresh()->delivery);
        $this->assertTrue($order->isPaid());
    }

    public function test_a_signed_in_reader_finds_their_purchases(): void
    {
        $this->add($this->song());
        $this->checkout();
        app(ShopCheckout::class)->markPaid($this->order(), 'a');
        $this->withReader(app(CommentGuard::class)->emailHash('ada@example.com'))->get('/reader')->assertSee('/shop/order/'.$this->order()->uuid, false);
        $this->withReader(app(CommentGuard::class)->emailHash('eve@example.com'))->get('/reader')->assertDontSee('/shop/order/', false);
    }
}
