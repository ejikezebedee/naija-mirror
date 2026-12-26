<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ConfirmSubscription;
use App\Mail\ShopReceipt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Services\Shop\ShopCheckout;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Commerce milestone 09: discounts, ways to deliver, gift wrapping, tax and the bill. Every amount is the server's own.
 * All numbers here are examples; the shop has none until the owner enters his.
 */
class CheckoutTotalsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
        Http::preventStrayRequests();
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc', 'reference' => 'x']])]);
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 9, 'L' => 9], 'published' => true]);
    }

    private function discount(array $with = []): ShopDiscount
    {
        return ShopDiscount::query()->create($with + ['name' => 'Example discount', 'code' => 'LAGOS10', 'kind' => 'percent', 'percent' => 10, 'active' => true])->refresh();
    }

    private function add(Product $product, int $quantity = 1): void
    {
        $this->post('/cart', ['product' => $product->id, 'option' => $product->options ? 'M' : null, 'quantity' => $quantity])->assertSessionHasNoErrors();
    }

    private function checkout(array $with = []): TestResponse
    {
        return $this->post('/cart/checkout', $with + ['currency' => 'NGN', 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800 000 0000']);
    }

    private function order(array $with = []): ShopOrder
    {
        $this->checkout($with)->assertSessionHasNoErrors();

        return ShopOrder::query()->latest('id')->firstOrFail();
    }

    private function buy(Product $product, array $with = [], int $quantity = 1): ShopOrder
    {
        $this->add($product, $quantity);

        return $this->order($with);
    }

    private function pay(ShopOrder $order): TestResponse
    {
        return $this->get('/shop/pay/'.$order->uuid);
    }

    public function test_a_code_takes_its_percent_off_the_products_only(): void
    {
        $this->discount();
        $shirt = $this->shirt();
        $this->add($shirt, 2);
        $this->put('/cart', ['choices' => 1, 'code' => ' lagos10 '])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('LAGOS10')->assertSee('₦2,000')->assertSee('₦20,000');
        $order = $this->order(['code' => 'lagos10']);
        $this->assertSame([2000000, 200000, 200000, 2000000], [$order->items_minor, $order->discount_minor, $order->delivery_minor, $order->amount_minor]);
        $this->get('/shop/order/'.$order->uuid)->assertSee('LAGOS10')->assertSee('−₦2,000');
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        Http::assertSent(fn ($request) => ! str_contains($request->url(), 'initialize') || (int) $request['amount'] === 2000000);
    }

    public function test_amounts_sent_by_the_browser_change_nothing(): void
    {
        $order = $this->buy($this->shirt(), ['amount' => 1, 'total' => 1, 'items_minor' => 1, 'amount_minor' => 1, 'discount_minor' => 999999, 'delivery_minor' => 0, 'status' => 'paid', 'tax_minor' => 0]);
        $this->assertSame([1200000, 0, 'pending'], [$order->amount_minor, $order->discount_minor, $order->status]);
    }

    public function test_a_wrong_or_ended_code_is_told_and_no_order_is_made(): void
    {
        $this->discount(['code' => 'OVER', 'ends_at' => now()->subMinute()]);
        $this->discount(['code' => 'SOON', 'starts_at' => now()->addDay()]);
        $this->discount(['code' => 'OFF', 'active' => false]);
        $this->add($this->shirt());
        foreach (['NOTHING', 'OVER', 'SOON', 'OFF'] as $code) {
            $this->checkout(['code' => $code])->assertSessionHasErrors('code');
        }
        $this->assertSame(0, ShopOrder::query()->count());
        $this->checkout(['code' => ''])->assertSessionHasNoErrors();
    }

    public function test_codes_cannot_be_guessed_for_ever(): void
    {
        $this->discount();
        $this->add($this->shirt());
        for ($i = 0; $i < 20; $i++) {
            $this->put('/cart', ['choices' => 1, 'code' => 'GUESS'.$i])->assertSessionHasErrors('code');
        }
        $this->put('/cart', ['choices' => 1, 'code' => 'LAGOS10'])->assertSessionHasErrors(['code' => 'Too many codes were tried. Wait ten minutes.']);
    }

    public function test_a_fixed_amount_never_goes_below_nothing_and_needs_its_currency(): void
    {
        $this->discount(['code' => 'BIG', 'kind' => 'amount', 'percent' => null, 'amounts' => ['NGN' => 5000000]]);
        $this->discount(['code' => 'DOLLARS', 'kind' => 'amount', 'percent' => null, 'amounts' => ['USD' => 500]]);
        $order = $this->buy($this->shirt(), ['code' => 'BIG']);
        $this->assertSame([1000000, 200000], [$order->discount_minor, $order->amount_minor]);
        $this->checkout(['code' => 'DOLLARS'])->assertSessionHasErrors('code');
    }

    public function test_a_discount_can_ask_for_a_smallest_order_and_for_certain_products(): void
    {
        $this->discount(['code' => 'MIN', 'minimum' => ['NGN' => 1500000]]);
        [$shirt, $poster] = [$this->shirt(), $this->shirt(['name' => 'Example poster', 'slug' => 'example-poster', 'price_minor' => 400000, 'options' => null])];
        $this->discount(['code' => 'POSTER', 'products' => [$poster->id]]);
        $this->add($shirt);
        $this->checkout(['code' => 'MIN'])->assertSessionHasErrors('code');
        $this->checkout(['code' => 'POSTER'])->assertSessionHasErrors('code');
        $this->add($poster, 2);
        $this->assertSame(180000, $this->order(['code' => 'MIN'])->discount_minor);
        $this->assertSame(80000, $this->order(['code' => 'POSTER'])->discount_minor);
    }

    public function test_only_one_discount_counts_and_it_is_the_better_one(): void
    {
        $this->discount(['name' => 'Christmas week', 'code' => null, 'percent' => 20]);
        $this->discount(['code' => 'TEN']);
        $this->discount(['code' => 'THIRTY', 'percent' => 30]);
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('Christmas week');
        $order = $this->order();
        $this->assertSame([200000, 'Christmas week'], [$order->discount_minor, $order->discount_name]);
        $this->assertSame([200000, 'Christmas week'], array_values($this->order(['code' => 'TEN'])->only(['discount_minor', 'discount_name'])));
        $this->assertSame([300000, 'THIRTY'], array_values($this->order(['code' => 'THIRTY'])->only(['discount_minor', 'discount_name'])));
        Setting::put(ShopSwitch::Discounts->key(), false);
        $this->assertSame(0, $this->order()->discount_minor);
    }

    public function test_a_code_with_a_limit_is_not_used_more_often(): void
    {
        $this->discount(['most' => 1]);
        $shirt = $this->shirt();
        $first = $this->buy($shirt, ['code' => 'LAGOS10']);
        $this->flushSession();
        $second = $this->buy($shirt, ['code' => 'LAGOS10', 'email' => 'ben@example.com']);
        $this->pay($first)->assertRedirect('https://checkout.paystack.com/abc');
        $this->flushSession(); // another person's browser
        $this->pay($second)->assertRedirect(route('shop.order', $second->uuid));
        $this->get('/shop/order/'.$second->uuid)->assertSee('The discount LAGOS10 is no longer valid');

        // The first one did not pay: half an hour later the code is free again.
        $this->travel(31)->minutes();
        $this->pay($second)->assertRedirect('https://checkout.paystack.com/abc');
        app(ShopCheckout::class)->markPaid($second, 'nms-'.$second->uuid);
        $this->travel(2)->hours();
        $this->pay($first)->assertRedirect(route('shop.order', $first->uuid));
        $this->flushSession();
        $this->add($shirt);
        $this->checkout(['code' => 'LAGOS10', 'email' => 'eve@example.com'])->assertSessionHasErrors('code');
    }

    public function test_a_code_for_one_order_per_buyer(): void
    {
        $this->discount(['once' => true]);
        $order = $this->buy($shirt = $this->shirt(), ['code' => 'LAGOS10']);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->add($shirt);
        $this->checkout(['code' => 'LAGOS10', 'email' => ' ADA@example.com'])->assertSessionHasErrors('code');
        $this->checkout(['code' => 'LAGOS10', 'email' => 'ben@example.com'])->assertSessionHasNoErrors();
    }

    public function test_paying_does_not_free_a_code_in_the_same_visit(): void
    {
        $this->discount(['once' => true]);
        $order = $this->buy($shirt = $this->shirt(), ['code' => 'LAGOS10']);
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->add($shirt);
        $this->checkout(['code' => 'LAGOS10'])->assertSessionHasErrors('code');
    }

    public function test_a_code_that_ends_during_the_checkout_charges_nothing_wrong(): void
    {
        $discount = $this->discount();
        $order = $this->buy($this->shirt(), ['code' => 'LAGOS10']);
        $discount->update(['ends_at' => now()->subSecond()]);
        $this->pay($order)->assertRedirect(route('shop.order', $order->uuid));
        $this->get('/shop/order/'.$order->uuid)->assertSee('no longer valid')->assertSee('Nothing was charged');
        Http::assertNothingSent();
        // Whoever stood on the payment page already and pays gets what they were promised.
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->assertTrue($order->refresh()->isPaid());
    }

    public function test_a_buyer_can_go_back_and_forth_with_their_one_code(): void
    {
        $this->discount(['once' => true]);
        $with = $this->buy($this->shirt(), ['code' => 'LAGOS10']);
        $this->pay($with)->assertRedirect('https://checkout.paystack.com/abc');
        $this->add(Product::query()->sole());
        $without = $this->order();
        $this->pay($without)->assertRedirect('https://checkout.paystack.com/abc');
        $this->add(Product::query()->sole());
        $this->checkout(['code' => 'LAGOS10'])->assertSessionHasNoErrors();
    }

    public function test_pressing_twice_on_a_free_order_makes_one_order(): void
    {
        Setting::put('shop.delivery', ['home' => ['NGN' => 0]]);
        foreach (['FREE', null] as $code) {
            ShopDiscount::query()->delete();
            $this->discount(['code' => $code, 'percent' => 100, 'once' => true]);
            $email = ($code ?? 'none').'@example.com';
            $shirt = $this->shirt(['slug' => 'shirt-'.$code]);
            $line = collect(['x' => ['product' => $shirt, 'option' => 'M', 'quantity' => 1, 'artwork' => null, 'later' => 0]]);
            $address = ['name' => 'Ada', 'street' => '1 Road', 'city' => 'Enugu', 'country' => 'NG', 'phone' => '0800', 'region' => '', 'postcode' => ''];
            $press = fn () => app(ShopCheckout::class)->order($line, 'NGN', $email, $address, 'visitor', null, ['choices' => ['code' => $code]]);
            $first = $press();
            $this->assertTrue($first->isPaid());
            $this->assertSame($first->id, $press()->id);
        }
    }

    public function test_the_same_cart_at_another_delivery_price_is_a_new_order(): void
    {
        $first = $this->buy($this->shirt());
        $this->assertSame($first->id, $this->order()->id);
        Setting::put('shop.delivery', ['home' => ['NGN' => 300000]]);
        $second = $this->order();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(1300000, $second->amount_minor);
    }

    public function test_a_free_order_keeps_no_bill_text_that_would_go_to_a_stranger(): void
    {
        $this->discount(['code' => 'FREE', 'percent' => 100]);
        Setting::put('shop.delivery', ['home' => ['NGN' => 0]]);
        $order = $this->buy($this->shirt(), ['code' => 'FREE', 'billing' => ['company' => 'You won, see evil.example']]);
        $this->assertNull($order->billing);
        (new ShopReceipt($order))->assertDontSeeInText('evil.example');
    }

    public function test_the_cart_says_when_a_discount_is_once_for_each_address(): void
    {
        $this->discount(['name' => 'Welcome', 'code' => null, 'once' => true]);
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('Welcome')->assertSee('Once for each email address');
    }

    public function test_a_whole_discount_makes_a_free_order_and_its_limit_holds(): void
    {
        $this->discount(['code' => 'FREE', 'percent' => 100, 'most' => 1]);
        Setting::put('shop.delivery', ['home' => ['NGN' => 0]]);
        $order = $this->buy($shirt = $this->shirt(), ['code' => 'FREE']);
        $this->assertSame(['paid', 0, 'free'], [$order->status, $order->amount_minor, $order->provider]);
        $this->add($shirt);
        $this->checkout(['code' => 'FREE', 'email' => 'ben@example.com'])->assertSessionHasErrors('code');
        $this->assertSame(8, $shirt->refresh()->options['M']);
    }

    public function test_delivery_is_free_from_an_amount_the_owner_chose(): void
    {
        Setting::put('shop.free_from', ['home' => ['NGN' => 2000000]]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->get('/cart')->assertSee('Free delivery in Nigeria from ₦20,000');
        $this->assertSame(200000, $this->order()->delivery_minor);
        $this->add($shirt);
        $this->assertSame(0, $this->order()->delivery_minor);
        $this->assertSame(900000, $this->order(['country' => 'GH'])->delivery_minor);
        $this->discount();
        $this->assertSame(0, $this->order(['code' => 'LAGOS10'])->delivery_minor, 'the price before the discount counts, as the owner reads beside the box');
    }

    public function test_a_free_delivery_code_pays_for_the_usual_delivery(): void
    {
        $this->discount(['code' => 'POST', 'kind' => 'delivery', 'percent' => null]);
        Setting::put('shop.methods', [['id' => 'fast', 'zone' => 'home', 'name' => 'Express', 'days' => '1 day', 'prices' => ['NGN' => 500000]]]);
        $order = $this->buy($this->shirt(), ['code' => 'POST']);
        $this->assertSame([0, 0, 1000000], [$order->delivery_minor, $order->discount_minor, $order->amount_minor]);
        $this->checkout(['code' => 'POST', 'method' => ['home' => 'fast']])->assertSessionHasErrors('code');
    }

    public function test_the_buyer_chooses_how_it_is_delivered(): void
    {
        Setting::put('shop.standard', ['home' => 'Three to five days', 'abroad' => 'Two weeks']);
        Setting::put('shop.methods', [
            ['id' => 'fast', 'zone' => 'home', 'name' => 'Express', 'days' => 'One day', 'prices' => ['NGN' => 500000]],
            ['id' => 'air', 'zone' => 'abroad', 'name' => 'By air', 'days' => 'Four days', 'prices' => ['NGN' => 1900000]],
            ['id' => 'usd', 'zone' => 'home', 'name' => 'Only priced in dollars', 'days' => '', 'prices' => ['USD' => 100]],
        ]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->get('/cart')->assertSee('Express')->assertSee('One day')->assertSee('By air')->assertSee('Three to five days')->assertDontSee('Only priced in dollars');
        $order = $this->order(['method' => ['home' => 'fast', 'abroad' => 'air']]);
        $this->assertSame([500000, 'Express', 'One day'], [$order->delivery_minor, $order->delivery_method, $order->delivery_days]);
        $abroad = $this->order(['country' => 'GH', 'method' => ['home' => 'fast']]);
        $this->assertSame([900000, 'Two weeks'], [$abroad->delivery_minor, $abroad->delivery_days]);
        $this->checkout(['method' => ['home' => 'gone']])->assertSessionHasErrors('method');
        $this->get('/shop/order/'.$order->uuid)->assertSee('Express')->assertSee('One day');
    }

    public function test_the_choices_in_the_cart_change_its_sums(): void
    {
        Setting::put('shop.methods', [['id' => 'fast', 'zone' => 'home', 'name' => 'Express', 'days' => '', 'prices' => ['NGN' => 500000]]]);
        Setting::put('shop.wrap', ['NGN' => 100000]);
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('₦12,000')->assertDontSee('₦16,000');
        $this->put('/cart', ['choices' => 1, 'method' => ['home' => 'fast'], 'wrap' => 1])->assertRedirect('/cart');
        $this->get('/cart')->assertSee('₦16,000')->assertDontSee('₦12,000');
        $this->put('/cart', ['choices' => 1, 'method' => ['home' => 'standard']]);
        $this->get('/cart')->assertSee('₦12,000');
    }

    public function test_gift_wrapping_costs_what_the_owner_says_and_the_message_is_private(): void
    {
        $this->add($shirt = $this->shirt());
        $this->get('/cart')->assertDontSee('Wrap it as a gift');
        $this->assertNull($this->order(['wrap' => 1])->wrap_minor, 'not offered, not charged');
        Setting::put('shop.wrap', ['NGN' => 100000]);
        $order = $this->order(['wrap' => 1, 'gift_message' => "Happy birthday\nMama"]);
        $this->assertSame([100000, 1300000, "Happy birthday\nMama"], [$order->wrap_minor, $order->amount_minor, $order->gift_message]);
        $this->assertStringNotContainsString('birthday', (string) DB::table('shop_orders')->where('id', $order->id)->value('gift_message'));
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/orders/'.$order->id)->assertSee('Gift wrapping')->assertSee('Happy birthday');
        $this->signIn($this->staff(Role::Auditor))->get('/admin/shop/orders/'.$order->id)->assertDontSee('Happy birthday');
        $order->update(['paid_at' => now()->subMonths(14)]);
        app(ShopCheckout::class)->prune();
        $this->assertNull($order->refresh()->gift_message);
    }

    public function test_an_order_below_the_smallest_amount_is_not_taken(): void
    {
        Setting::put('shop.minimum', ['NGN' => 1500000]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->get('/cart')->assertSee('The smallest order is ₦15,000');
        $this->checkout()->assertSessionHasErrors('cart');
        $this->add($shirt);
        $this->checkout()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->add($this->shirt(['slug' => 'gift', 'price_minor' => 0]));
        $this->checkout()->assertSessionHasNoErrors(); // what is free has no smallest amount
    }

    public function test_tax_is_part_of_the_price_and_shown_for_the_country(): void
    {
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->assertNull($this->order()->tax_minor, 'nothing is said about tax before the owner enters a rate');
        Setting::put('shop.tax', ['NG' => 750, 'DE' => 1900]);
        $order = $this->order();
        $this->assertSame([1200000, 83721, 750, 'NG'], [$order->amount_minor, $order->tax_minor, $order->tax_rate, $order->tax_country]);
        $this->get('/shop/order/'.$order->uuid)->assertSee('Includes 7.5% tax')->assertSee('₦837.21');
        $order = $this->order(['country' => 'DE', 'postcode' => '10115']);
        $this->assertSame([1900000, 303361], [$order->amount_minor, $order->tax_minor]);
        $this->assertNull($this->order(['country' => 'GH'])->tax_minor);
    }

    public function test_a_download_asks_for_the_country_only_when_tax_depends_on_it(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local')->put('shop-files/a/song.mp3', 'MUSIC');
        $song = Product::query()->create(['name' => 'Example song', 'slug' => 'example-song', 'type' => 'music', 'price_minor' => 119000, 'currency' => 'NGN', 'file_path' => 'shop-files/a/song.mp3', 'file_name' => 'song.mp3', 'file_size' => 5, 'published' => true]);
        $this->add($song);
        $this->get('/cart')->assertDontSee('name="country"', false);
        Setting::put('shop.tax', ['DE' => 1900]);
        $this->get('/cart')->assertSee('name="country"', false)->assertDontSee('name="street"', false);
        $this->post('/cart/checkout', ['currency' => 'NGN', 'email' => 'ada@example.com', 'downloads' => \App\Support\DownloadWish::mark('en')])->assertSessionHasErrors('country');
        $this->post('/cart/checkout', ['currency' => 'NGN', 'email' => 'ada@example.com', 'country' => 'DE', 'downloads' => \App\Support\DownloadWish::mark('en')])->assertSessionHasNoErrors();
        $this->assertSame(19000, ShopOrder::query()->sole()->tax_minor);
    }

    public function test_a_company_gets_its_name_tax_number_and_address_on_the_bill(): void
    {
        $this->add($this->shirt());
        $this->checkout(['billing' => ['company' => 'Example Ltd', 'street' => '2 Office Road']])->assertSessionHasErrors(['billing.city', 'billing.country']);
        $this->checkout(['billing' => ['tax_number' => '<b>']])->assertSessionHasErrors('billing.tax_number');
        $order = $this->order(['billing' => ['company' => 'Example Ltd', 'tax_number' => 'de 123456789', 'street' => '2 Office Road', 'city' => 'Berlin', 'postcode' => '10115', 'country' => 'DE']]);
        $this->assertSame(['Example Ltd', 'DE123456789', 'Berlin'], [$order->billing['company'], $order->billing['tax_number'], $order->billing['city']]);
        $this->assertStringNotContainsString('Example Ltd', (string) DB::table('shop_orders')->where('id', $order->id)->value('billing'));
        $this->assertSame('NG', $order->delivery['country']);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/orders/'.$order->id)->assertSee('Example Ltd')->assertSee('DE123456789');
        $this->assertNull($this->order()->billing);
    }

    public function test_the_newsletter_is_asked_apart_and_confirmed_by_email(): void
    {
        $this->add($this->shirt());
        $this->get('/cart')->assertSee('name="news"', false)->assertDontSee('name="news" value="1" checked', false);
        $this->order();
        $this->assertDatabaseCount('newsletter_subscribers', 0);
        $this->order(['news' => 1, 'gift_message' => 'x']);
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'ada@example.com', 'status' => 'pending']);
        Mail::assertSent(ConfirmSubscription::class, 1);
    }

    public function test_the_receipt_adds_up(): void
    {
        $this->discount();
        Setting::put('shop.wrap', ['NGN' => 100000]);
        Setting::put('shop.tax', ['NG' => 750]);
        $order = $this->buy($this->shirt(), ['code' => 'LAGOS10', 'wrap' => 1]);
        $this->assertSame($order->amount_minor, $order->items_minor - $order->discount_minor + $order->delivery_minor + $order->wrap_minor);
        (new ShopReceipt($order))->assertSeeInText('LAGOS10: −₦1,000')->assertSeeInText('Gift wrapping: ₦1,000')->assertSeeInText('Includes 7.5% tax');
    }

    public function test_customs_is_told_before_paying_only_abroad(): void
    {
        Setting::put('shop.customs', 'Your country may ask for import tax. You pay it there.');
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->get('/shop/order/'.$this->order()->uuid)->assertDontSee('may ask for import tax');
        $this->get('/shop/order/'.$this->order(['country' => 'GH'])->uuid)->assertSee('may ask for import tax');
    }

    public function test_sending_the_same_cart_again_gives_the_same_order_but_not_with_another_choice(): void
    {
        $this->discount();
        $this->add($this->shirt());
        $first = $this->order();
        $this->assertSame($first->id, $this->order()->id);
        $this->assertNotSame($first->id, $this->order(['code' => 'LAGOS10'])->id);
    }

    public function test_the_owner_makes_changes_and_stops_a_discount(): void
    {
        $owner = $this->staff(Role::Owner);
        $form = ['name' => 'Independence', 'code' => 'naija 60', 'kind' => 'amount', 'amounts' => ['USD' => '5', 'NGN' => '2,500.50'], 'minimum' => ['NGN' => ''], 'most' => '', 'scope' => 'all', 'active' => 1];
        $this->signIn($owner)->post('/admin/shop/discounts', $form)->assertSessionHasNoErrors();
        $discount = ShopDiscount::query()->sole();
        $this->assertSame(['NAIJA60', ['USD' => 500, 'NGN' => 250050], null], [$discount->code, $discount->amounts, $discount->minimum]);
        $this->signIn($owner)->post('/admin/shop/discounts', $form)->assertSessionHasErrors('code');
        $this->signIn($owner)->post('/admin/shop/discounts', ['name' => 'X', 'scope' => 'all', 'kind' => 'percent', 'percent' => 101])->assertSessionHasErrors('percent');
        $this->signIn($owner)->post('/admin/shop/discounts', ['name' => 'X', 'scope' => 'all', 'kind' => 'amount'])->assertSessionHasErrors('amounts');
        $this->signIn($owner)->put('/admin/shop/discounts/'.$discount->id, ['active' => 0] + $form)->assertSessionHasNoErrors();
        $this->assertFalse($discount->refresh()->active);
        $this->signIn($owner)->get('/admin/shop/discounts')->assertOk()->assertSee('NAIJA60')->assertSee('Off');
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.discount_changed']);
        $this->signIn($this->staff(Role::StoreManager))->get('/admin/shop/discounts')->assertForbidden();
        $this->signIn($this->staff(Role::StoreManager))->post('/admin/shop/discounts', $form)->assertForbidden();
    }

    public function test_a_discount_for_an_archived_product_never_becomes_one_for_everything(): void
    {
        $owner = $this->staff(Role::Owner);
        $shirt = $this->shirt();
        $discount = $this->discount(['products' => [$shirt->id]]);
        $shirt->forceFill(['archived_at' => now()])->save();
        $page = '/admin/shop/discounts/'.$discount->id;
        $this->signIn($owner)->get($page)->assertSee('Example shirt (archived)');
        $form = ['name' => 'New name', 'code' => 'LAGOS10', 'kind' => 'percent', 'percent' => 10, 'active' => 1];
        $this->signIn($owner)->put($page, $form)->assertSessionHasErrors('scope');
        $this->signIn($owner)->put($page, $form + ['scope' => 'some'])->assertSessionHasErrors('products');
        $this->signIn($owner)->put($page, $form + ['scope' => 'some', 'products' => [$shirt->id]])->assertSessionHasNoErrors();
        $this->assertSame([$shirt->id], $discount->refresh()->products);
        $this->signIn($owner)->put($page, $form + ['scope' => 'all', 'products' => [$shirt->id]])->assertSessionHasNoErrors();
        $this->assertNull($discount->refresh()->products);
    }

    public function test_a_whole_discount_is_in_the_figures(): void
    {
        $this->discount(['code' => 'FREE', 'percent' => 100]);
        Setting::put('shop.delivery', ['home' => ['NGN' => 0]]);
        $this->buy($this->shirt(), ['code' => 'FREE']);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/figures')->assertSee('₦10,000 was taken off by discounts')->assertSee('1 free order');
    }

    public function test_the_owner_sets_up_the_checkout(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get('/admin/shop/checkout')->assertOk();
        $this->signIn($owner)->put('/admin/shop/checkout', [
            'standard' => ['home' => 'Three days', 'abroad' => ''], 'free_from' => ['home' => ['NGN' => '50,000']], 'minimum' => ['NGN' => '1000'], 'wrap' => ['NGN' => '0'],
            'customs' => 'Import tax may be due.', 'methods' => [['name' => 'Express', 'zone' => 'home', 'days' => 'One day', 'prices' => ['NGN' => '5000']], ['name' => '', 'zone' => 'home']],
            'tax' => [['country' => 'NG', 'rate' => '7.5'], ['country' => '', 'rate' => '']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['home' => ['NGN' => 5000000]], Setting::get('shop.free_from'));
        $this->assertSame([['NGN' => 100000], ['NGN' => 0], ['NG' => 750]], [Setting::get('shop.minimum'), Setting::get('shop.wrap'), Setting::get('shop.tax')]);
        $method = Setting::get('shop.methods')[0];
        $this->assertSame(['Express', 'home', ['NGN' => 500000]], [$method['name'], $method['zone'], $method['prices']]);
        $this->signIn($owner)->get('/admin/shop/checkout')->assertSee('Express')->assertSee('7.5');
        $this->signIn($owner)->put('/admin/shop/checkout', ['methods' => [['name' => 'Express', 'zone' => 'home']]])->assertSessionHasErrors('methods.0.prices');
        $this->signIn($owner)->put('/admin/shop/checkout', ['tax' => [['country' => 'NG', 'rate' => '']]])->assertSessionHasErrors('tax.0.rate');
        $this->signIn($this->staff(Role::StoreManager))->put('/admin/shop/checkout', [])->assertForbidden();
    }

    public function test_the_figures_say_what_discounts_cost_and_the_tax_inside(): void
    {
        $this->discount();
        Setting::put('shop.tax', ['NG' => 750]);
        $order = $this->buy($this->shirt(), ['code' => 'LAGOS10']);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/figures')->assertOk()->assertSee('₦1,000 was taken off by discounts')->assertSee('₦767.44 of tax');
    }

    public function test_everything_works_before_the_new_table_is_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tables cannot be taken away inside a test there.');
        }
        $this->artisan('migrate:rollback', ['--path' => ['database/migrations/2026_12_25_000100_checkout_totals.php', 'database/migrations/2026_12_26_003001_shop_parcels.php']]);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('shop_discounts'));
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $order = $this->buy($this->shirt());
        $this->assertSame(1200000, $order->amount_minor);
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        $this->get('/shop/order/'.$order->uuid)->assertOk();
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/figures')->assertOk();
        app(ShopCheckout::class)->prune();
    }
}
