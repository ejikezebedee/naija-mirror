<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\ShopCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Commerce milestone 16: first orders, buy some get some, collections, places, and discounts that count together. All numbers are examples. */
class ShopPromotionsTest extends TestCase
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
        return ShopDiscount::query()->create($with + ['name' => 'Example discount', 'code' => 'EXAMPLE10', 'kind' => 'percent', 'percent' => 10, 'active' => true])->refresh();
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

    private function paid(ShopOrder $order): ShopOrder
    {
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    private function poster(array $with = []): Product
    {
        return $this->shirt($with + ['name' => 'Example poster', 'slug' => 'example-poster', 'price_minor' => 400000, 'options' => null]);
    }

    public function test_buy_two_get_the_cheapest_free(): void
    {
        $this->discount(['code' => null, 'name' => 'Three for two', 'kind' => 'buy_get', 'percent' => null, 'buy_pieces' => 2, 'get_pieces' => 1]);
        [$shirt, $poster] = [$this->shirt(), $this->poster()];
        $this->add($shirt);
        $this->add($poster);
        $this->get('/cart')->assertDontSee('Three for two');
        $this->add($shirt);
        $this->get('/cart')->assertSee('Three for two')->assertSee('−₦4,000');
        $order = $this->order();
        $this->assertSame([2400000, 400000, 'Three for two', 2200000], [$order->items_minor, $order->discount_minor, $order->discount_name, $order->amount_minor]);
        // Six pieces: the two cheapest are free.
        $this->flushSession();
        $this->add($shirt, 3);
        $this->add($poster, 3);
        $this->assertSame(800000, $this->order(['email' => 'eve@example.com'])->discount_minor);
    }

    public function test_the_second_one_can_be_cheaper_instead_of_free(): void
    {
        $this->discount(['code' => 'SECOND', 'kind' => 'buy_get', 'percent' => 50, 'buy_pieces' => 1, 'get_pieces' => 1]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->checkout(['code' => 'SECOND'])->assertSessionHasErrors(['code' => 'The code SECOND needs 2 of its products in the cart.']);
        $this->add($shirt);
        $this->assertSame(500000, $this->order(['code' => 'SECOND'])->discount_minor);
    }

    public function test_a_discount_can_be_for_a_collection_and_for_many_pieces(): void
    {
        $collection = ProductCollection::query()->create(['name' => 'Example collection', 'slug' => 'example-collection']);
        $this->discount(['code' => 'COLLECTION', 'collections' => [$collection->id]]);
        $this->discount(['code' => 'MANY', 'min_pieces' => 3]);
        [$shirt, $poster] = [$this->shirt(['collection_id' => $collection->id]), $this->poster()];
        $this->add($poster);
        $this->checkout(['code' => 'COLLECTION'])->assertSessionHasErrors(['code' => 'The code COLLECTION is for other products.']);
        $this->add($shirt);
        $this->assertSame(100000, $this->order(['code' => 'COLLECTION'])->discount_minor);
        $this->checkout(['code' => 'MANY'])->assertSessionHasErrors(['code' => 'The code MANY needs 3 of its products in the cart.']);
        $this->add($shirt);
        $this->assertSame(240000, $this->order(['code' => 'MANY'])->discount_minor);
    }

    public function test_a_first_order_code_is_refused_for_someone_who_bought_before(): void
    {
        $this->discount(['code' => 'WELCOME', 'first_order' => true]);
        $shirt = $this->shirt();
        $first = $this->buy($shirt, ['code' => 'WELCOME']);
        $this->assertSame(100000, $first->discount_minor);
        $this->get('/cart')->assertSee('Only on a first order');
        $this->pay($first);
        // Its payment page is open, so a second order at the same time does not get it as well.
        $this->flushSession();
        $this->add($shirt);
        $this->checkout(['code' => 'WELCOME', 'email' => 'ADA@example.com'])->assertSessionHasErrors(['code' => 'The code WELCOME is only for a first order.']);
        $this->paid($first);
        $this->travel(2)->hours();
        $this->checkout(['code' => 'WELCOME'])->assertSessionHasErrors('code');
        $this->checkout(['code' => 'WELCOME', 'email' => 'new@example.com'])->assertSessionHasNoErrors();
    }

    public function test_an_automatic_first_order_discount_is_promised_only_when_the_buyer_is_known(): void
    {
        $this->discount(['code' => null, 'name' => 'Example welcome', 'first_order' => true]);
        $shirt = $this->shirt();
        $this->add($shirt);
        $this->get('/cart')->assertSee('First order? “Example welcome” comes off when you continue with your email address.')->assertDontSee('−₦1,000');
        $order = $this->order();
        $this->assertSame([100000, 'Example welcome'], [$order->discount_minor, $order->discount_name]);
        $this->paid($order);
        $this->flushSession();
        $this->add($shirt);
        $this->assertSame(0, $this->order()->discount_minor);
        $this->withReader(app(CommentGuard::class)->emailHash('new@example.com'));
        $this->get('/cart')->assertSee('−₦1,000');
    }

    public function test_a_discount_can_count_in_one_part_of_the_world(): void
    {
        $this->discount(['code' => 'ABROAD', 'zone' => 'abroad']);
        $this->add($this->shirt());
        $this->checkout(['code' => 'ABROAD'])->assertSessionHasErrors(['code' => 'The code ABROAD is only for orders to other countries.']);
        $this->assertSame(100000, $this->order(['code' => 'ABROAD', 'country' => 'DE', 'postcode' => '10115'])->discount_minor);
    }

    public function test_discounts_count_together_only_when_the_owner_allows_it_for_both(): void
    {
        $this->discount(['code' => null, 'name' => 'Example spring']);
        $this->discount(['code' => 'PLUS', 'kind' => 'amount', 'percent' => null, 'amounts' => ['NGN' => 150000], 'stacks' => true]);
        $this->add($this->shirt());
        $this->assertSame([150000, 'PLUS'], [($order = $this->order(['code' => 'PLUS']))->discount_minor, $order->discount_name]);
        $this->assertSame(0, DB::table('shop_order_discounts')->count());
    }

    public function test_what_each_one_took_off_is_kept_with_the_order(): void
    {
        $spring = $this->discount(['code' => null, 'name' => 'Example spring', 'stacks' => true]);
        $code = $this->discount(['code' => 'PLUS', 'kind' => 'amount', 'percent' => null, 'amounts' => ['NGN' => 150000], 'stacks' => true]);
        $this->add($this->shirt());
        $order = $this->order(['code' => 'PLUS']);
        $this->assertSame([250000, 'Example spring + PLUS', 950000], [$order->discount_minor, $order->discount_name, $order->amount_minor]);
        $this->assertSame([[$spring->id, 'Example spring', 100000], [$code->id, 'PLUS', 150000]], DB::table('shop_order_discounts')->where('order_id', $order->id)->orderBy('id')->get()->map(fn ($row) => [(int) $row->discount_id, $row->name, (int) $row->minor])->all());
        $this->get('/cart')->assertSee('Example spring + PLUS')->assertSee('−₦2,500');
        $this->get('/shop/order/'.$order->uuid)->assertSee('Example spring + PLUS')->assertSee('−₦2,500');
    }

    public function test_a_better_single_one_wins_over_two_that_count_together(): void
    {
        $this->discount(['code' => null, 'name' => 'Example spring', 'stacks' => true]);
        $this->discount(['code' => 'PLUS', 'kind' => 'amount', 'percent' => null, 'amounts' => ['NGN' => 150000], 'stacks' => true]);
        $this->add($this->shirt());
        $this->discount(['code' => null, 'name' => 'Example half', 'percent' => 50]);
        $this->assertSame([500000, 'Example half'], [($order = $this->order(['code' => 'PLUS']))->discount_minor, $order->discount_name]);
    }

    public function test_together_they_never_go_below_nothing_and_can_make_delivery_free(): void
    {
        $this->discount(['code' => null, 'name' => 'Example big', 'percent' => 80, 'stacks' => true]);
        $this->discount(['code' => null, 'name' => 'Example post', 'kind' => 'delivery', 'percent' => null, 'stacks' => true]);
        $this->discount(['code' => 'MORE', 'percent' => 70, 'stacks' => true]);
        $order = $this->buy($this->shirt(), ['code' => 'MORE']);
        $this->assertSame([1000000, 0, 0, 'paid'], [$order->discount_minor, $order->delivery_minor, $order->amount_minor, $order->status]);
        $this->assertSame([800000, 200000, 0], DB::table('shop_order_discounts')->where('name', '!=', 'Example post')->pluck('minor')->map(fn ($m) => (int) $m)->push(0)->all());
        $this->assertSame(200000, (int) DB::table('shop_order_discounts')->where('name', 'Example post')->value('minor'));
    }

    public function test_every_discount_of_an_order_is_checked_and_counted(): void
    {
        $this->discount(['code' => null, 'name' => 'Example spring', 'stacks' => true]);
        $second = $this->discount(['code' => 'ONLYONE', 'percent' => 5, 'stacks' => true, 'most' => 1]);
        $shirt = $this->shirt();
        $order = $this->buy($shirt, ['code' => 'ONLYONE']);
        $second->update(['active' => false]);
        $this->pay($order)->assertRedirect(route('shop.order', $order->uuid))->assertSessionHas('payment');
        $second->update(['active' => true]);
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        $this->flushSession();
        $this->add($shirt);
        $this->checkout(['code' => 'ONLYONE', 'email' => 'eve@example.com'])->assertSessionHasErrors('code');
        $this->paid($order);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/discounts')->assertOk()->assertSee('1 of 1');
        $this->travel(2)->hours();
        $this->assertTrue($second->isUsedUp(null));
    }

    public function test_the_owner_makes_these_in_the_admin(): void
    {
        $collection = ProductCollection::query()->create(['name' => 'Example collection', 'slug' => 'example-collection']);
        $owner = $this->staff(Role::Owner);
        $form = ['name' => 'Example three', 'kind' => 'buy_get', 'scope' => 'collections', 'collections' => [$collection->id], 'buy_pieces' => '2', 'get_pieces' => '1', 'min_pieces' => '', 'zone' => 'home', 'first_order' => '1', 'stacks' => '1', 'active' => '1'];
        $this->signIn($owner)->post('/admin/shop/discounts', $form)->assertSessionHasNoErrors();
        $made = ShopDiscount::query()->sole();
        $this->assertSame(['buy_get', [$collection->id], null, 2, 1, null, 'home', true, true], [$made->kind, $made->collections, $made->products, $made->buy_pieces, $made->get_pieces, $made->min_pieces, $made->zone, $made->first_order, $made->stacks]);
        $this->signIn($owner)->post('/admin/shop/discounts', ['buy_pieces' => ''] + $form)->assertSessionHasErrors('buy_pieces');
        $this->signIn($owner)->post('/admin/shop/discounts', ['collections' => []] + $form)->assertSessionHasErrors('collections');
        $this->signIn($owner)->get('/admin/shop/discounts')->assertOk()->assertSee('Buy 2, get 1 free');
        $this->signIn($owner)->get('/admin/shop/discounts/'.$made->id)->assertOk()->assertSee('Example collection');
    }

    public function test_the_checkout_works_before_the_new_columns_are_there(): void
    {
        $this->discount();
        \Illuminate\Support\Facades\Schema::drop('shop_order_discounts');
        \Illuminate\Support\Facades\Schema::table('shop_discounts', fn ($table) => $table->dropColumn(['first_order', 'collections', 'buy_pieces', 'get_pieces', 'min_pieces', 'zone', 'stacks']));
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $order = $this->buy($this->shirt(), ['code' => 'EXAMPLE10']);
        $this->assertSame(100000, $order->discount_minor);
        $this->pay($order)->assertRedirect('https://checkout.paystack.com/abc');
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/discounts')->assertOk();
        $this->post('/admin/shop/discounts', ['name' => 'Example', 'kind' => 'percent', 'percent' => '5', 'scope' => 'all', 'active' => '1'])->assertSessionHasNoErrors();
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
    }
}
