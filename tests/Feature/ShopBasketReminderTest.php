<?php

namespace Tests\Feature;

use App\Mail\BasketLeft;
use App\Models\BasketReminder;
use App\Models\CustomerBasket;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** One email about a cart somebody left: only when the owner opened it, and only to people who asked for it. */
class ShopBasketReminderTest extends TestCase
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

    private function open(): void
    {
        Setting::put(ShopSwitch::Reminders->key(), true);
    }

    private function shirt(): Product
    {
        return Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'type' => 'clothing', 'price_minor' => 1000000, 'currency' => 'NGN', 'options' => ['M' => 9], 'published' => true]);
    }

    /** Ada said yes and left a shirt in the cart. */
    private function left(): Product
    {
        $this->open();
        $shirt = $this->shirt();
        $this->withReader($this->hash());
        $this->post('/reader/cart-reminder', ['email' => 'Ada@example.com', 'agree' => '1'])->assertSessionHasNoErrors();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1])->assertSessionHasNoErrors();

        return $shirt;
    }

    private function remind(): void
    {
        $this->artisan('shop:remind')->assertSuccessful();
    }

    public function test_it_is_closed_until_the_owner_opens_it(): void
    {
        $this->assertFalse(ShopSwitch::Reminders->isOn());
        $this->withReader($this->hash())->get('/reader')->assertOk()->assertDontSee('Reminder of your cart');
        $this->post('/reader/cart-reminder', ['email' => 'ada@example.com', 'agree' => '1'])->assertNotFound();
        $this->get('/privacy')->assertDontSee('If you ask for a reminder of your cart');
        $this->left();
        Setting::put(ShopSwitch::Reminders->key(), false);
        $this->travel(25)->hours();
        $this->remind();
        Mail::assertNothingSent();
        $this->get('/reader')->assertSee('Stop it');
    }

    public function test_only_an_own_yes_with_the_accounts_own_address_counts(): void
    {
        $this->open();
        $this->post('/reader/cart-reminder', ['email' => 'ada@example.com', 'agree' => '1'])->assertRedirect(route('reader'));
        $this->withReader($this->hash())->get('/reader')->assertSee('Reminder of your cart');
        $this->post('/reader/cart-reminder', ['email' => 'ada@example.com'])->assertSessionHasErrorsIn('account', 'agree');
        $this->post('/reader/cart-reminder', ['email' => 'eve@example.com', 'agree' => '1'])->assertSessionHasErrorsIn('account', 'email');
        $this->assertSame(0, BasketReminder::query()->count());
        $this->post('/reader/cart-reminder', ['email' => 'ada@example.com', 'agree' => '1'])->assertSessionHasNoErrors();
        $yes = BasketReminder::query()->sole();
        $this->assertSame(['ada@example.com', BasketReminder::CONSENT], [$yes->email, $yes->consent]);
        $this->assertStringNotContainsString('ada@example.com', (string) DB::table('basket_reminders')->value('email'));
        $this->get('/privacy')->assertSee('If you ask for a reminder of your cart');
        $this->get('/reader')->assertSee('Stop it');
        $this->delete('/reader/cart-reminder')->assertRedirect(route('reader'));
        $this->assertSame(0, BasketReminder::query()->count());
    }

    public function test_one_reminder_after_a_day_and_never_a_second_for_the_same_cart(): void
    {
        $shirt = $this->left();
        $this->remind();
        Mail::assertNothingSent();
        $this->travel(25)->hours();
        $this->remind();
        $this->remind();
        Mail::assertSent(BasketLeft::class, 1);
        Mail::assertSent(BasketLeft::class, function (BasketLeft $mail): bool {
            $text = $mail->render();
            $this->assertStringContainsString('Example shirt', $text);
            $this->assertStringContainsString(route('shop.cart'), $text);
            $this->assertStringContainsString('/shop/reminder/', $text);
            $this->assertStringContainsString('One-Click', $mail->headers()->text['List-Unsubscribe-Post']);

            return $mail->hasTo('ada@example.com');
        });
        // A changed cart may be told again, but not within a week.
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1]);
        $this->travel(25)->hours();
        $this->remind();
        Mail::assertSent(BasketLeft::class, 1);
    }

    public function test_nothing_is_sent_without_a_yes_or_for_what_cannot_be_bought(): void
    {
        $this->open();
        $shirt = $this->shirt();
        $this->withReader($this->hash())->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 1]);
        $this->travel(25)->hours();
        $this->remind();
        $this->post('/reader/cart-reminder', ['email' => 'ada@example.com', 'agree' => '1'])->assertSessionHasNoErrors();
        $shirt->update(['published' => false]);
        $this->remind();
        CustomerBasket::query()->update(['lines' => []]);
        $this->remind();
        Mail::assertNothingSent();
    }

    public function test_a_very_old_cart_and_one_that_was_bought_are_left_alone(): void
    {
        $this->left();
        $this->travel(8)->days();
        $this->remind();
        CustomerBasket::query()->update(['updated_at' => now()->subHours(30)]);
        \App\Models\ShopOrder::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'paid', 'currency' => 'NGN', 'items_minor' => 100, 'amount_minor' => 100, 'email' => 'ada@example.com', 'email_hash' => $this->hash(), 'provider' => 'free', 'paid_at' => now()]);
        $this->remind();
        Mail::assertNothingSent();
    }

    public function test_someone_who_left_the_newsletter_afterwards_gets_nothing(): void
    {
        $this->left();
        $this->travel(1)->hours();
        \App\Models\NewsletterSubscriber::query()->create(['email' => 'ada@example.com', 'status' => 'unsubscribed', 'unsubscribed_at' => now(), 'consent_text' => 'Example']);
        $this->travel(25)->hours();
        $this->remind();
        Mail::assertNothingSent();
    }

    public function test_the_email_stops_with_one_click_and_without_signing_in(): void
    {
        $this->left();
        $link = BasketReminder::query()->sole()->stopUrl();
        $this->flushSession();
        $this->get(route('shop.reminder.stop', BasketReminder::query()->sole()->uuid))->assertForbidden();
        $this->get($link)->assertOk()->assertSee('Stop these emails');
        $this->assertSame(1, BasketReminder::query()->count(), 'opening the page alone stops nothing: some mail programs open every link');
        $this->post($link, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('no more reminders');
        $this->assertSame(0, BasketReminder::query()->count());
        $this->post($link)->assertOk();
        $this->travel(25)->hours();
        $this->remind();
        Mail::assertNothingSent();
    }

    public function test_it_is_in_the_account_file_and_goes_with_the_account(): void
    {
        $this->left();
        $this->assertSame('ada@example.com', $this->get('/reader/data')->json('cart_reminder.email'));
        $this->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'));
        $this->assertSame(0, BasketReminder::query()->count());
    }
}
