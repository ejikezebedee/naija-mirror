<?php

namespace Tests\Feature;

use App\Mail\ShopReceipt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\ShopCheckout;
use App\Support\DownloadWish;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Commerce COM-32-019: whoever pays for a download agrees to get it at once and knows what is lost by that. */
class ShopDownloadWishTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
    }

    private function song(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Example song', 'slug' => 'example-song', 'type' => 'music', 'price_minor' => 500, 'currency' => 'USD', 'other_prices' => ['NGN' => 300000],
            'file_path' => 'shop-files/a/song.mp3', 'file_name' => 'song.mp3', 'file_size' => 5, 'published' => true]);
    }

    private function add(Product $product, ?string $size = null): void
    {
        $this->post('/cart', ['product' => $product->id, 'option' => $size, 'quantity' => 1])->assertSessionHasNoErrors();
    }

    private function checkout(array $with = []): TestResponse
    {
        return $this->post('/cart/checkout', $with + ['currency' => 'NGN', 'email' => 'ada@example.com']);
    }

    public function test_a_paid_download_needs_the_tick_and_the_order_keeps_the_exact_words(): void
    {
        $this->add($this->song());
        $page = $this->get('/cart')->assertOk()->assertSee(DownloadWish::WORDS['en'])->assertSee(DownloadWish::WORDS['de']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'name="downloads"'), 'one box, never two');
        $this->assertDoesNotMatchRegularExpression('/name="downloads"[^>]*\schecked/', (string) $page->getContent());
        foreach ([[], ['downloads' => '1'], ['downloads' => ['x']], ['downloads' => 'I agree to nothing']] as $without) {
            $this->checkout($without)->assertSessionHasErrors('downloads');
        }
        $this->assertSame(0, ShopOrder::query()->count());

        foreach (['en', 'de'] as $language) {
            $this->travelTo('2026-12-26 10:00:00');
            $this->checkout(['downloads' => DownloadWish::mark($language)])->assertSessionHasNoErrors();
            $order = ShopOrder::query()->latest('id')->firstOrFail();
            $this->assertSame(DownloadWish::WORDS[$language], $order->download_wish);
            $this->assertSame('2026-12-26 10:00:00', $order->download_wish_at?->toDateTimeString());
            $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('You agreed to this on 26 December 2026 at 10:00 UTC:')->assertSee(DownloadWish::WORDS[$language]);
        }
        $this->assertSame(2, ShopOrder::query()->count(), 'other words are another order');
        $this->travel(5)->minutes();
        $this->checkout(['downloads' => DownloadWish::mark('de')])->assertSessionHasNoErrors();
        $this->assertSame(2, ShopOrder::query()->count(), 'the same order again');
    }

    public function test_the_receipt_confirms_it_and_the_office_can_read_it(): void
    {
        $this->travelTo('2026-12-26 10:00:00');
        $this->add($this->song());
        $this->checkout(['downloads' => DownloadWish::mark('de'), 'language' => 'de'])->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);
        Mail::assertSent(ShopReceipt::class, function (ShopReceipt $mail): bool {
            $words = $mail->render();

            return str_contains(html_entity_decode($words), DownloadWish::WORDS['de']) && str_contains($words, 'Damit haben Sie sich am 26. Dezember 2026 um 10:00 Uhr (UTC) einverstanden erklärt. Wir bestätigen es Ihnen hiermit:');
        });
        $this->signIn($this->staff(\App\Enums\Role::Owner))->get(route('admin.shop.order', $order))->assertOk()->assertSee('The buyer agreed on 26 December 2026, 10:00 UTC')->assertSee(DownloadWish::WORDS['de']);
        $return = $this->returned($order->refresh());
        $this->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee(DownloadWish::WORDS['de']);
    }

    public function test_nobody_else_sees_anything_of_it(): void
    {
        $shirt = $this->shirt(['other_prices' => ['NGN' => 1500000]]);
        $free = $this->song(['price_minor' => 0, 'other_prices' => null]);
        $this->add($shirt, 'M');
        $this->add($free);
        $this->get('/cart')->assertOk()->assertDontSee('name="downloads"', false);
        $address = ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => 'Enugu', 'phone' => '+234 800 000 0000'];
        // Somebody who sends the box anyway agreed to nothing we asked.
        $this->checkout($address + ['downloads' => DownloadWish::mark('en')])->assertSessionHasNoErrors();
        $order = ShopOrder::query()->sole();
        $this->assertNull($order->download_wish);
        $this->assertNull($order->download_wish_at);
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertDontSee('You agreed to this');
        $this->assertStringNotContainsString('agreed', (new ShopReceipt($order))->render());
    }

    public function test_a_shirt_and_a_paid_download_together_ask_once_and_the_switch_ends_it(): void
    {
        $this->add($this->shirt(['other_prices' => ['NGN' => 1500000]]), 'M');
        $this->add($this->song());
        $this->get('/cart')->assertOk()->assertSee('name="downloads"', false);
        Setting::put(ShopSwitch::DownloadWish->key(), false);
        $this->get('/cart')->assertOk()->assertDontSee('name="downloads"', false);
    }

    public function test_the_privacy_page_says_that_we_keep_it(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('If you pay for a download');
    }
}
