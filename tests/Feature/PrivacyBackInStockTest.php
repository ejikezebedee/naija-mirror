<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopRestockWish;
use App\Services\Shop\BackInStock;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The words about "Tell me when it is back" on the real privacy page, as the owner approved them on 2026-12-26. They open the form. */
class PrivacyBackInStockTest extends TestCase
{
    use RefreshDatabase;

    private const APPROVED = 'If you ask us to tell you when something is back: We keep your email address (encrypted), the product and size you asked for, the words you agreed to and when, and the language of the page. '
        .'First we send you a link to confirm your address. If you do not click it, we delete your request after 2 days. We email you once when it can be bought again, and then we delete your request. '
        .'We also delete it after 6 months, when you stop it with one click in the email, or when you delete your account. We use the address for nothing else.';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 900000]]);
    }

    private function words(): string
    {
        return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $this->get('/privacy')->assertOk()->getContent())));
    }

    public function test_the_page_has_the_approved_words_and_the_form_is_open(): void
    {
        $this->assertSame(1, substr_count($this->words(), self::APPROVED));
        // The words name these two times.
        $this->assertSame([2, 6], [BackInStock::UNCONFIRMED_DAYS, BackInStock::KEPT_MONTHS]);

        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 0, 'L' => 4], 'published' => true]);
        $this->get('/shop/example-shirt')->assertOk()->assertSee('Tell me when it is back');
        $this->post('/shop/back-in-stock', ['product' => $shirt->id, 'size' => 'M', 'email' => 'ada@example.com'])->assertSessionHasNoErrors();
        $this->assertSame(1, ShopRestockWish::query()->count());
    }

    public function test_switched_off_the_words_stay_until_the_last_request_is_deleted(): void
    {
        $shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 0], 'published' => true]);
        $this->post('/shop/back-in-stock', ['product' => $shirt->id, 'size' => 'M', 'email' => 'ada@example.com'])->assertSessionHasNoErrors();
        Setting::put(ShopSwitch::BackInStock->key(), false);
        $this->assertStringContainsString(self::APPROVED, $this->words());
        ShopRestockWish::query()->delete();
        $this->assertStringNotContainsString('when something is back', $this->words());
    }
}
