<?php

namespace Tests\Feature;

use App\Models\CustomerBasket;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use App\Support\Cart;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Commerce milestone 09: the basket that stays with an account, changed sizes, and what is saved for later. */
class BasketTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
    }

    private function hash(string $email = 'ada@example.com'): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5, 'L' => 5, 'XL' => 0], 'published' => true]);
    }

    private function take(Product $product, string $size = 'M', int $quantity = 1): void
    {
        $this->post('/cart', ['product' => $product->id, 'option' => $size, 'quantity' => $quantity])->assertSessionHasNoErrors();
    }

    /** @return array<string, int> what is in the basket of this browser, by size */
    private function inside(): array
    {
        $this->get('/cart')->assertOk();

        return (new Cart(session()->driver()))->lines()->mapWithKeys(fn (array $l) => [(string) $l['option'] => $l['quantity']])->all();
    }

    private function key(string $size = 'M'): string
    {
        return (string) (new Cart(session()->driver()))->lines()->search(fn (array $l) => $l['option'] === $size);
    }

    public function test_a_signed_in_buyer_finds_the_basket_on_another_device(): void
    {
        $shirt = $this->shirt();
        $this->withReader($this->hash());
        $this->take($shirt, 'M', 2);
        $this->flushSession();
        $this->assertSame([], $this->inside(), 'a stranger sees nothing of it');

        $this->withReader($this->hash());
        $this->assertSame(['M' => 2], $this->inside());
        $this->withReader($this->hash('ben@example.com'));
        $this->assertSame([], $this->inside(), 'nor does somebody else who signs in at this browser');
    }

    public function test_a_change_on_one_device_is_seen_on_the_other(): void
    {
        $shirt = $this->shirt();
        $this->withReader($this->hash());
        $this->take($shirt);
        $this->assertSame(['M' => 1], $this->inside());
        // The other device takes it out.
        CustomerBasket::query()->where('email_hash', $this->hash())->firstOrFail()->update(['lines' => []]);
        $this->assertSame([], $this->inside());
    }

    public function test_signing_in_puts_both_baskets_together(): void
    {
        $shirt = $this->shirt();
        $this->withReader($this->hash());
        $this->take($shirt, 'M', 3);
        $this->take($shirt, 'L', 1);
        $this->flushSession();

        $this->take($shirt, 'M', 1);
        $this->withReader($this->hash());
        $this->assertSame(['M' => 3, 'L' => 1], $this->inside(), 'the bigger number counts, never both added');
        $this->assertSame(['M' => 3, 'L' => 1], $this->inside(), 'and once only');
    }

    public function test_signing_out_leaves_nothing_on_a_shared_computer(): void
    {
        $this->withReader($this->hash());
        $this->take($this->shirt());
        $this->post('/reader/logout');
        $this->assertSame([], $this->inside());
        $this->assertSame(1, CustomerBasket::query()->count(), 'the account keeps it');
    }

    public function test_the_quantity_and_the_size_can_be_changed_and_a_line_removed(): void
    {
        $shirt = $this->shirt();
        $this->take($shirt, 'M', 1);
        $this->take($shirt, 'L', 1);
        $this->inside();
        $this->put('/cart', ['quantity' => [$this->key() => 3]])->assertRedirect('/cart');
        $this->assertSame(['M' => 3, 'L' => 1], $this->inside());
        $this->put('/cart', ['option' => [$this->key() => 'L']])->assertSessionHasNoErrors();
        $this->assertSame(['L' => 4], $this->inside(), 'the same size is one line');
        $this->put('/cart', ['option' => [$this->key('L') => 'XL']])->assertSessionHasErrors('option');
        $this->put('/cart', ['option' => [$this->key('L') => 'Huge']])->assertSessionHasErrors('option');
        $this->assertSame(['L' => 4], $this->inside());
        $this->put('/cart', ['quantity' => [$this->key('L') => 4], 'remove' => $this->key('L')]);
        $this->assertSame([], $this->inside());
    }

    public function test_two_sizes_can_be_swapped_at_once(): void
    {
        $shirt = $this->shirt();
        $this->take($shirt, 'M', 1);
        $this->take($shirt, 'L', 2);
        $this->inside();
        $this->put('/cart', ['option' => [$this->key() => 'L', $this->key('L') => 'M']])->assertSessionHasNoErrors();
        $this->assertEquals(['L' => 1, 'M' => 2], $this->inside());
    }

    public function test_what_can_no_longer_be_bought_is_told_once_and_does_not_stay_in_the_basket(): void
    {
        $gone = $this->shirt(['name' => 'Gone shirt', 'slug' => 'gone']);
        $sold = $this->shirt(['name' => 'Sold shirt', 'slug' => 'sold']);
        $this->withReader($this->hash());
        $this->take($gone);
        $this->take($sold);
        $gone->update(['published' => false]);
        $sold->update(['options' => ['M' => 0, 'L' => 5]]);
        $this->get('/cart')->assertSee('Your cart has changed')->assertSee('Saved for later')->assertSee('Sold shirt');
        $this->get('/cart')->assertDontSee('Your cart has changed')->assertSee('Saved for later');
        $basket = CustomerBasket::query()->sole();
        $this->assertSame([[], [$sold->id]], [$basket->lines, array_column($basket->saved, 'product')]);
    }

    public function test_paying_takes_out_only_what_was_ordered(): void
    {
        \Illuminate\Support\Facades\Http::fake(['api.paystack.co/*' => \Illuminate\Support\Facades\Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc', 'reference' => 'x']])]);
        $shirt = $this->shirt();
        $this->withReader($this->hash());
        $this->take($shirt, 'M', 1);
        $this->post('/cart/checkout', ['currency' => 'NGN', 'email' => 'ada@example.com', 'name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'phone' => '+234 800 000 0000'])->assertSessionHasNoErrors();
        $order = \App\Models\ShopOrder::query()->sole();
        $this->take($shirt, 'M', 1);
        $this->take($shirt, 'L', 2);
        $this->get('/shop/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');
        $this->assertSame(['M' => 1, 'L' => 2], $this->inside());
    }

    public function test_the_owner_can_keep_baskets_out_of_accounts(): void
    {
        Setting::put(ShopSwitch::Baskets->key(), false);
        $this->withReader($this->hash());
        $this->take($this->shirt());
        $this->assertSame(['M' => 1], $this->inside());
        $this->assertSame(0, CustomerBasket::query()->count());
    }

    public function test_something_is_saved_for_later_and_taken_back(): void
    {
        $shirt = $this->shirt();
        $this->take($shirt, 'M', 2);
        $this->inside();
        $this->put('/cart', ['later' => $this->key()])->assertRedirect('/cart');
        $this->assertSame([], $this->inside());
        $this->get('/cart')->assertSee('Saved for later')->assertSee('Example shirt');
        $key = array_key_first((new Cart(session()->driver()))->saved()->all());
        $this->post('/cart/saved', ['key' => $key, 'do' => 'move'])->assertSessionHasNoErrors();
        $this->assertSame(['M' => 1], $this->inside());
        $this->get('/cart')->assertDontSee('Saved for later');
    }

    public function test_a_product_is_saved_from_its_own_page_also_when_it_is_sold_out(): void
    {
        $gone = $this->shirt(['options' => null, 'stock' => 0]);
        $this->get('/shop/example-shirt')->assertSee('Sold out')->assertSee('Save for later');
        $this->post('/cart', ['product' => $gone->id, 'save' => 1])->assertRedirect('/cart')->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('Saved for later')->assertSee('Sold out');
        $key = array_key_first((new Cart(session()->driver()))->saved()->all());
        $this->post('/cart/saved', ['key' => $key, 'do' => 'move'])->assertSessionHasErrors('product');
        $this->post('/cart/saved', ['key' => $key, 'do' => 'remove']);
        $this->get('/cart')->assertDontSee('Saved for later'); // the menu of the site names the shirt too
    }

    public function test_what_was_saved_goes_with_the_account(): void
    {
        $this->post('/cart', ['product' => $this->shirt()->id, 'save' => 1]);
        $this->withReader($this->hash());
        $this->get('/cart')->assertSee('Example shirt');
        $this->flushSession();
        $this->withReader($this->hash());
        $this->get('/cart')->assertSee('Saved for later')->assertSee('Example shirt');
    }

    public function test_the_basket_is_in_the_copy_and_goes_with_the_account(): void
    {
        $this->withReader($this->hash());
        $this->take($this->shirt(), 'L', 2);
        $copy = json_decode($this->get('/reader/data')->streamedContent(), true);
        $this->assertSame([['name' => 'Example shirt', 'size' => 'L', 'quantity' => 2]], $copy['basket']);
        $this->delete('/reader', ['sure' => 1]);
        $this->assertSame(0, CustomerBasket::query()->count());
    }

    public function test_a_basket_nobody_touched_for_half_a_year_is_deleted(): void
    {
        $this->withReader($this->hash());
        $this->take($this->shirt());
        $this->artisan('shop:reconcile --all');
        $this->assertSame(1, CustomerBasket::query()->count());
        DB::table('customer_baskets')->update(['updated_at' => now()->subDays(181)]);
        $this->artisan('shop:reconcile --all');
        $this->assertSame(0, CustomerBasket::query()->count());
    }

    public function test_a_basket_works_before_the_new_table_is_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tables cannot be taken away inside a test there.');
        }
        \Illuminate\Support\Facades\Schema::drop('customer_baskets');
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->withReader($this->hash());
        $this->take($this->shirt());
        $this->assertSame(['M' => 1], $this->inside());
    }
}
