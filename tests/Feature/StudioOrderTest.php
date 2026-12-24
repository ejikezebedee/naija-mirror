<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\MakePrintFiles;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\ShopCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** An approved design in the cart, in the order and at the printer. SIMULATION: payments are the practice ones. */
class StudioOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        config(['membership.gateway' => 'practice']);
        Setting::put('membership.charge_usd', true);
        Setting::put('shop.delivery', ['home' => ['USD' => 200], 'abroad' => ['USD' => 2500]]);
    }

    private function shirt(array $with = []): Product
    {
        // Small print sizes keep the test quick.
        $studio = ['areas' => ['front' => ['w' => 60, 'h' => 80, 'safe' => 2], 'back' => ['w' => 60, 'h' => 80, 'safe' => 2]], 'min_dpi' => 150, 'min_text' => 2, 'min_line' => 0.2, 'shirt' => '#ffffff', 'extra' => ['USD' => 500]];

        return Product::query()->create($with + ['name' => 'Plain shirt', 'slug' => 'plain-shirt', 'type' => 'clothing', 'price_minor' => 2000, 'currency' => 'USD', 'other_prices' => ['NGN' => 3000000],
            'options' => ['M' => 3, 'L' => null], 'studio' => $studio, 'published' => true]);
    }

    private function approved(string $words = 'Naija', array $sides = ['front']): string
    {
        $text = ['id' => 'a', 'type' => 'text', 'x' => 30, 'y' => 40, 'text' => $words, 'font' => 'serif', 'size' => 8, 'colour' => '#0a5a28'];
        $id = $this->postJson('/studio/designs', ['product' => 'plain-shirt', 'name' => 'Mine', 'content' => ['sides' => array_fill_keys($sides, [$text])]])->assertCreated()->json('id');

        return $this->postJson("/studio/designs/{$id}/approve", ['revision' => 1, 'rights' => true])->assertCreated()->json('artwork');
    }

    private function add(?string $artwork, array $with = []): TestResponse
    {
        return $this->from('/cart')->post(route('shop.cart.add'), $with + ['product' => Product::query()->value('id'), 'option' => 'M', 'artwork' => $artwork]);
    }

    private function checkout(): TestResponse
    {
        return $this->from('/cart')->post(route('shop.checkout'), ['currency' => 'USD', 'email' => 'buyer@example.com', 'name' => 'Ada', 'street' => '1 Road', 'city' => 'Lagos', 'country' => 'NG', 'phone' => '0800']);
    }

    public function test_the_price_counts_the_printed_sides_and_only_in_a_currency_with_an_extra_price(): void
    {
        $this->shirt();
        $this->add($this->approved('Naija', ['front', 'back']), ['quantity' => 2])->assertSessionHasNoErrors()->assertRedirect(route('shop.cart'));
        $cart = $this->get('/cart')->assertOk()->assertSee('$30')->assertSee('Your own design')->assertDontSee('₦');
        $this->assertStringContainsString('$62', (string) $cart->getContent(), 'two shirts and delivery');
        $this->checkout()->assertSessionHasNoErrors();
        $item = ShopOrder::query()->sole()->items()->sole();
        $this->assertSame([3000, 2, OrderArtwork::query()->value('id')], [$item->unit_minor, $item->quantity, $item->artwork_id]);
        $this->assertSame(6200, ShopOrder::query()->sole()->amount_minor);
        $this->assertStringContainsString('own design', $item->label());
        $this->assertSame(2000, Product::query()->sole()->price_minor, 'the shirt itself keeps its price');
    }

    public function test_a_plain_shirt_and_two_designs_are_three_lines_that_share_the_stock(): void
    {
        $this->shirt();
        $this->add(null)->assertSessionHasNoErrors();
        $this->add($first = $this->approved('One'))->assertSessionHasNoErrors();
        $this->add($first)->assertSessionHasNoErrors();
        $this->add($this->approved('Two'))->assertSessionHasErrors('quantity');
        $this->add($this->approved('Two'), ['option' => 'L'])->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('data-cart-count="4"', false);
        // Someone else buys one: the cart may not promise more than is left.
        Product::query()->sole()->update(['options' => ['M' => 2, 'L' => null]]);
        $this->get('/cart')->assertSee('data-cart-count="3"', false);
        $this->checkout()->assertSessionHasNoErrors();
        $this->assertSame([2000, 2500, 2500], ShopOrder::query()->sole()->items()->orderBy('unit_minor')->pluck('unit_minor')->all());
    }

    public function test_the_payment_stops_when_the_lines_together_are_more_than_what_is_left(): void
    {
        $this->shirt();
        $this->add(null);
        $this->add($this->approved(), ['quantity' => 2]);
        $this->checkout()->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->assertTrue(app(ShopCheckout::class)->inStock($order));
        Product::query()->sole()->update(['options' => ['M' => 2, 'L' => null]]);
        $this->assertFalse(app(ShopCheckout::class)->inStock($order));
    }

    public function test_nobody_orders_with_another_persons_design_or_on_another_shirt(): void
    {
        $this->shirt();
        $mine = $this->approved();
        $other = $this->shirt(['slug' => 'other', 'name' => 'Other shirt']);
        $this->add($mine, ['product' => $other->id])->assertSessionHasErrors('artwork');
        $this->get("/studio/approved/{$mine}/front")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushSession();
        $this->add($mine)->assertSessionHasErrors('artwork');
        $this->get("/studio/approved/{$mine}/front")->assertNotFound();
        $this->add('nonsense')->assertSessionHasErrors('artwork');
    }

    public function test_a_design_leaves_the_cart_when_the_print_sizes_change_or_the_studio_closes(): void
    {
        $shirt = $this->shirt();
        $this->add($this->approved());
        $studio = $shirt->studio;
        $shirt->update(['studio' => array_replace_recursive($studio, ['areas' => ['front' => ['w' => 50]]])]);
        $this->get('/cart')->assertSee('Your cart is empty');
        $shirt->update(['studio' => $studio]);
        $this->get('/cart')->assertSee('Your own design');
        $shirt->update(['studio' => null]);
        $this->get('/cart')->assertSee('Your cart is empty');
    }

    public function test_a_design_approved_before_signing_in_can_still_be_ordered(): void
    {
        $this->shirt();
        $artwork = $this->approved();
        \Illuminate\Support\Facades\DB::table('reader_profiles')->insertOrIgnore(['email_hash' => str_repeat('a', 64), 'created_at' => now(), 'epoch' => 1]);
        $this->withSession(['reader_hash' => str_repeat('a', 64), 'reader_epoch' => 1]);
        $this->add($artwork)->assertSessionHasNoErrors();
        $this->get("/studio/approved/{$artwork}/front")->assertOk();
    }

    public function test_the_same_cart_with_another_design_is_another_order(): void
    {
        $this->shirt();
        $this->add($this->approved('One'));
        $this->checkout();
        $this->checkout();
        $this->assertSame(1, ShopOrder::query()->count());
        (new \App\Support\Cart(session()->driver()))->clear();
        session()->save();
        $this->add($this->approved('Two'));
        $this->checkout();
        $this->assertSame(2, ShopOrder::query()->count());
    }

    public function test_after_payment_the_printers_files_are_made_and_only_staff_get_them(): void
    {
        $this->shirt();
        $this->add($this->approved());
        $this->checkout();
        $order = ShopOrder::query()->sole();
        $artwork = OrderArtwork::query()->sole();
        $this->get(route('shop.order', $order->uuid))->assertSee(route('shop.order.design', [$order->uuid, $order->items()->value('id'), 'front']), false);
        $this->get(route('shop.order.design', [$order->uuid, $order->items()->value('id'), 'front']))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('shop.order.design', [$order->uuid, $order->items()->value('id'), 'back']))->assertNotFound();
        $this->assertFalse($artwork->hasPrints(), 'nothing is made before the payment');

        app(ShopCheckout::class)->markPaid($order, 'practice');
        $this->assertTrue($artwork->hasPrints());
        [$width] = (array) getimagesizefromstring((string) Storage::disk('local')->get($artwork->printPath('front', 'png')));
        $this->assertSame((int) round(60 / 25.4 * 300), $width);

        $file = fn (string $type) => route('admin.shop.order.design', [$order, $order->items()->value('id'), 'front', $type]);
        $this->get($file('pdf'))->assertRedirect();
        $this->signIn($this->staff(Role::Author))->get($file('pdf'))->assertForbidden();
        $this->signIn($this->staff(Role::Owner));
        $this->get(route('admin.shop.order', $order))->assertOk()->assertSee($file('pdf'), false)->assertSee($file('picture'), false);
        $this->get($file('pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('plain-shirt-'.$order->number().'-front.pdf');
        $this->get($file('svg'))->assertOk()->assertHeader('Content-Disposition');
        $this->get($file('picture'))->assertOk();
        $this->get($file('exe'))->assertNotFound();
    }

    public function test_print_files_that_were_not_made_are_made_later_and_a_damaged_design_is_never_printed(): void
    {
        $this->shirt();
        $this->add($this->approved());
        $this->checkout();
        $order = ShopOrder::query()->sole();
        $artwork = OrderArtwork::query()->sole();
        Queue::fake();
        app(ShopCheckout::class)->markPaid($order, 'practice');
        Queue::assertPushed(MakePrintFiles::class, 1);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $order))->assertSee('being made');
        // One hour later the first one is lost.
        $this->travel(1)->hours();
        $this->artisan('shop:reconcile');
        Queue::assertPushed(MakePrintFiles::class, 2);

        OrderArtwork::query()->toBase()->update(['content' => json_encode(['sides' => ['front' => []]])]);
        try {
            (new MakePrintFiles($artwork->id))->handle();
            $this->fail('A changed design was printed.');
        } catch (\LogicException) {
        }
        $this->assertFalse($artwork->refresh()->hasPrints());
        $this->get(route('admin.shop.order', $order))->assertSee('Do not print');
    }

    public function test_the_shirts_page_leads_to_the_studio(): void
    {
        $shirt = $this->shirt();
        $this->get('/shop/plain-shirt')->assertSee(route('shop.design', 'plain-shirt'), false);
        $this->get('/shop/plain-shirt/design')->assertOk()->assertSee('name="option"', false)->assertSee(route('shop.cart.add'), false);
        $shirt->update(['studio' => null]);
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/shop/plain-shirt')->assertDontSee('/shop/plain-shirt/design', false);
    }
}
