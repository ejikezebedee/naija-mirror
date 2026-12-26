<?php

namespace Tests\Feature;

use App\Http\Middleware\KeepCart;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use App\Support\Cart;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Somebody without an account finds their cart again in the same browser after the session ended. */
class ShopCartKeptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5, 'L' => 5], 'published' => true]);
    }

    /** Takes the cookie the browser was given, ends the session, and comes back with the cookie only. */
    private function comeBack(\Illuminate\Testing\TestResponse $last): ?string
    {
        $cookie = $last->getCookie(KeepCart::COOKIE);
        $this->flushSession();
        $this->app['session']->driver()->flush();
        $this->defaultCookies = [];
        if ($cookie !== null && ! $cookie->isCleared()) {
            $this->withCookie(KeepCart::COOKIE, (string) $cookie->getValue());
        }

        return $cookie?->getValue();
    }

    /** @return array<string, int> */
    private function inside(): array
    {
        $this->get('/cart')->assertOk();

        return (new Cart(session()->driver()))->lines()->mapWithKeys(fn (array $l) => [(string) $l['option'] => $l['quantity']])->all();
    }

    public function test_the_cart_and_what_was_saved_come_back_after_the_session_ended(): void
    {
        $shirt = $this->shirt();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2])->assertSessionHasNoErrors();
        $last = $this->post('/cart', ['product' => $shirt->id, 'option' => 'L', 'save' => '1']);
        $cookie = $last->getCookie(KeepCart::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->comeBack($last);
        $this->assertSame(['M' => 2], $this->inside());
        $this->get('/cart')->assertSee('Saved for later')->assertSee('data-cart-minutes="'.(30 * 1440).'"', false);
    }

    public function test_nobody_gets_the_cookie_without_putting_something_into_the_cart(): void
    {
        $this->shirt();
        foreach (['/cart', '/shop', '/shop/example-shirt'] as $page) {
            $this->get($page)->assertOk()->assertCookieMissing(KeepCart::COOKIE);
        }
    }

    public function test_an_emptied_cart_takes_the_cookie_away(): void
    {
        $shirt = $this->shirt();
        $last = $this->post('/cart', ['product' => $shirt->id, 'option' => 'M']);
        $this->comeBack($last);
        $this->inside();
        $key = (string) (new Cart(session()->driver()))->lines()->keys()->first();
        $this->put('/cart', ['remove' => $key])->assertCookieExpired(KeepCart::COOKIE);
    }

    public function test_what_was_paid_for_meanwhile_does_not_come_back(): void
    {
        $shirt = $this->shirt();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 3]);
        $order = ShopOrder::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'email' => 'ada@example.com', 'email_hash' => 'x', 'status' => ShopOrder::PENDING, 'currency' => 'NGN', 'items_minor' => 2550000, 'amount_minor' => 2550000, 'delivery_minor' => 0, 'provider' => 'paystack', 'reference' => 'example-ref']);
        $order->items()->create(['product_id' => $shirt->id, 'name' => 'Example shirt', 'option' => 'M', 'quantity' => 3, 'unit_minor' => 850000]);
        (new Cart(session()->driver()))->hold($order);
        $last = $this->get('/cart');
        // The payment company told us; the buyer never came back to the shop's page.
        $order->update(['status' => ShopOrder::PAID, 'paid_at' => now()]);
        $this->comeBack($last);
        $this->assertSame([], $this->inside());
    }

    public function test_what_somebody_buys_again_after_paying_comes_back(): void
    {
        $shirt = $this->shirt();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2]);
        $order = ShopOrder::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'email' => 'ada@example.com', 'email_hash' => 'x', 'status' => ShopOrder::PENDING, 'currency' => 'NGN', 'items_minor' => 1700000, 'amount_minor' => 1700000, 'delivery_minor' => 0, 'provider' => 'paystack', 'reference' => 'example-ref']);
        $order->items()->create(['product_id' => $shirt->id, 'name' => 'Example shirt', 'option' => 'M', 'quantity' => 2, 'unit_minor' => 850000]);
        $cart = new Cart(session()->driver());
        $cart->hold($order);
        $cart->ordered($order);
        $order->update(['status' => ShopOrder::PAID, 'paid_at' => now()]);
        $last = $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1]);
        $this->comeBack($last);
        $this->assertSame(['M' => 1], $this->inside());
    }

    public function test_a_signed_in_customers_cart_is_not_kept_in_the_browser(): void
    {
        $shirt = $this->shirt();
        $last = $this->post('/cart', ['product' => $shirt->id, 'option' => 'M']);
        $this->comeBack($last);
        $this->withReader(app(CommentGuard::class)->emailHash('ada@example.com'));
        $this->get('/cart')->assertOk()->assertCookieExpired(KeepCart::COOKIE)->assertSee('data-cart-minutes="'.config('session.lifetime').'"', false);
    }

    public function test_the_switch_ends_it_and_the_cookie_page_tells_of_it_only_while_it_is_on(): void
    {
        $this->shirt();
        $this->get(route('cookies'))->assertOk()->assertSee(KeepCart::COOKIE);
        $this->get(route('privacy'))->assertOk()->assertSee('your browser also remembers them for 30 days');
        Setting::put(ShopSwitch::Baskets->key(), false);
        $this->get(route('cookies'))->assertDontSee('<code>'.KeepCart::COOKIE.'</code>', false);
        $this->withCookie(KeepCart::COOKIE, '{"lines":[[1,"M",1,null]],"saved":[],"visitor":"x","order":null}');
        $this->assertSame([], $this->inside());
    }

    public function test_an_odd_cookie_never_breaks_the_page(): void
    {
        foreach (['', 'x', '[]', '{"lines":"a"}', '{"lines":[[1]]}', '{"lines":[["a",["b"],"c",5]],"saved":[1]}'] as $odd) {
            $this->flushSession();
            $this->withCookie(KeepCart::COOKIE, $odd);
            $this->get('/cart')->assertOk();
        }
    }

    /** The account's cart is in the session of this browser, then the account leaves it in one of three ways. */
    private function signedInWithACart(): Product
    {
        $shirt = $this->shirt(['studio' => StudioTest::STUDIO, 'options' => ['M' => null]]);
        $hash = app(CommentGuard::class)->emailHash('ada@example.com');
        \Illuminate\Support\Facades\DB::table('reader_profiles')->insert(['email_hash' => $hash, 'created_at' => now(), 'epoch' => 1]);
        $this->withSession(['reader_hash' => $hash, 'reader_epoch' => 1]);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2])->assertSessionHasNoErrors();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'save' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['M' => 2], $this->inside());
        $this->get('/shop/example-shirt')->assertOk();
        $this->assertNotEmpty(session('shop.looked'));

        return $shirt;
    }

    /** What the next person at the same computer gets, on the pages that never ask for the cart themselves first. */
    private function assertNothingIsLeft(): void
    {
        $this->assertNull(session('reader_hash'));
        $this->assertEmpty(session('shop.looked'), 'and not what the customer looked at');
        foreach (['/shop', '/shop/example-shirt/design', '/studio/designs', '/shop/example-shirt', '/cart'] as $page) {
            $cookie = $this->get($page)->assertOk()->getCookie(KeepCart::COOKIE);
            $this->assertTrue($cookie === null || $cookie->isCleared(), $page.' keeps the cart of the account in this browser');
        }
        $this->assertSame([], $this->inside());
        $this->get('/cart')->assertDontSee('Saved for later');
        foreach (['shop.cart', 'shop.cart_designs', 'shop.saved', 'shop.choices', 'shop.cart_account', 'shop.held_order', 'shop.opened_orders'] as $key) {
            $this->assertEmpty(session($key), $key);
        }
        $this->assertSame(1, \App\Models\CustomerBasket::query()->count(), 'the account keeps it');
    }

    public function test_after_signing_out_nothing_of_the_account_goes_into_the_browser(): void
    {
        $this->signedInWithACart();
        $marker = session('shop.visitor');
        $this->withSession(['shop.opened_orders' => [1], 'shop.held_order' => 1]);
        $this->post('/reader/logout')->assertCookieExpired(KeepCart::COOKIE);
        $this->assertTrue($marker === null || session('shop.visitor') !== $marker, 'the next person is another visitor');
        $this->assertNothingIsLeft();
    }

    public function test_the_same_when_the_account_was_signed_out_everywhere(): void
    {
        $this->signedInWithACart();
        \Illuminate\Support\Facades\DB::table('reader_profiles')->increment('epoch');
        $cookie = $this->get('/shop/example-shirt/design')->assertOk()->getCookie(KeepCart::COOKIE);
        $this->assertTrue($cookie === null || $cookie->isCleared(), 'already in the request that ends the session');
        $this->assertNothingIsLeft();
    }

    public function test_a_visitor_without_an_account_keeps_the_cart_on_the_same_pages(): void
    {
        $shirt = $this->shirt(['studio' => StudioTest::STUDIO, 'options' => ['M' => null]]);
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2]);
        $last = $this->get('/shop/example-shirt/design')->assertOk();
        $this->assertNotNull($last->getCookie(KeepCart::COOKIE));
        $this->comeBack($last);
        $this->assertSame(['M' => 2], $this->inside());
    }

    public function test_the_same_when_paying_for_a_membership_with_another_address_ends_the_sign_in(): void
    {
        $this->signedInWithACart();
        Setting::put('features.membership', true);
        $order = \App\Models\MembershipOrder::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'join', 'plan' => 'month', 'amount_minor' => 100000, 'currency' => 'NGN', 'email_hash' => 'somebody-else', 'email' => 'bola@example.com', 'provider' => 'paystack']);
        $this->get(route('membership.pay', $order->uuid))->assertRedirect(route('reader', ['change' => 1]));
        $this->assertNothingIsLeft();
    }
}
