<?php

namespace Tests\Feature;

use App\Mail\ReaderCode;
use App\Models\CustomerAddress;
use App\Models\Design;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Devices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\ReadsPhrases;
use Tests\TestCase;

/** "My account": where somebody is signed in, what is new, returns, own designs, and changing an address. */
class ShopAccountTest extends TestCase
{
    use ReadsPhrases, RefreshDatabase;

    private const EDGE = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36 Edg/143.0';

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
    }

    private function hash(string $email = 'ada@example.com'): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }

    /** The real way in, with the emailed code. @return array<string, mixed> the session of this browser */
    private function signInOn(string $browser, string $email = 'ada@example.com'): array
    {
        $this->flushSession();
        $this->travel(61)->seconds();
        $this->withHeader('User-Agent', $browser)->post('/reader/code', ['address' => $email])->assertSessionHasNoErrors();
        $code = Mail::sent(ReaderCode::class)->last()->code;
        $this->post('/reader/verify', ['code' => $code]);
        $this->assertSame($this->hash($email), session('reader_hash'));

        return session()->all();
    }

    /** @param  array<string, mixed>  $session */
    private function as(array $session): static
    {
        $this->flushSession();

        return $this->withSession($session);
    }

    public function test_every_signed_in_device_is_listed_and_one_can_be_signed_out(): void
    {
        $home = $this->signInOn(self::EDGE);
        $phone = $this->signInOn(self::PHONE);
        $this->as($phone)->get('/reader')->assertOk()->assertSee('Safari on iPhone / iPad')->assertSee('This device')->assertSee('Edge on Windows');
        $row = (array) DB::table('reader_devices')->first();
        $this->assertEqualsCanonicalizing(['id', 'email_hash', 'token', 'name', 'created_at', 'seen_on'], array_keys($row), 'no address and no whole browser name');
        $this->assertNotContains($home[Devices::MARK], $row, 'the mark itself is only in the session');

        $edge = DB::table('reader_devices')->where('name', 'Edge on Windows')->value('id');
        $this->as($this->signInOn(self::EDGE, 'eve@example.com'))->delete('/reader/devices/'.$edge)->assertNotFound();
        $this->as($phone)->delete('/reader/devices/'.$edge)->assertRedirect(route('reader'));
        $this->as($home)->get('/reader')->assertOk()->assertSee('Email me a code')->assertSessionMissing('reader_hash');
        $this->as($phone)->get('/reader')->assertSee('My account')->assertDontSee('Edge on Windows');
    }

    public function test_signing_out_takes_the_device_off_and_everywhere_leaves_only_this_one(): void
    {
        $home = $this->signInOn(self::EDGE);
        $phone = $this->signInOn(self::PHONE);
        $this->as($phone)->post('/reader/everywhere');
        $phone = session()->all();
        $this->assertSame(['Safari on iPhone / iPad'], DB::table('reader_devices')->pluck('name')->all());
        $this->as($home)->get('/reader')->assertSessionMissing('reader_hash');
        $this->as($phone)->post('/reader/logout');
        $this->assertSame(0, DB::table('reader_devices')->count());
    }

    public function test_a_session_from_before_this_list_stays_signed_in_and_joins_it(): void
    {
        DB::table('reader_profiles')->insert(['email_hash' => $this->hash(), 'created_at' => now()]);
        $this->withSession(['reader_hash' => $this->hash(), 'reader_epoch' => (int) DB::table('reader_profiles')->value('epoch')])->get('/reader')->assertSee('My account')->assertSee('This device');
        $this->assertSame(1, DB::table('reader_devices')->count());
        $this->get('/reader')->assertSee('This device');
        $this->assertSame(1, DB::table('reader_devices')->count());
    }

    public function test_old_devices_are_forgotten_and_the_account_takes_its_own_along(): void
    {
        $session = $this->signInOn(self::EDGE);
        DB::table('reader_devices')->insert(['email_hash' => 'x', 'token' => 'y', 'name' => 'Old', 'created_at' => now()->subYear(), 'seen_on' => now()->subYear()->toDateString()]);
        $this->artisan('shop:marketing');
        $this->assertSame(['Edge on Windows'], DB::table('reader_devices')->pluck('name')->all());
        $file = $this->as($session)->get('/reader/data')->streamedContent();
        $this->assertStringContainsString('Edge on Windows', $file);
        $this->as($session)->delete('/reader', ['sure' => '1']);
        $this->assertSame(0, DB::table('reader_devices')->count());
    }

    public function test_the_email_with_the_code_says_where_it_was_asked_for(): void
    {
        $this->signInOn(self::EDGE);
        $this->assertStringContainsString('Edge on Windows', Mail::sent(ReaderCode::class)->last()->render());
        $this->flushSession();
        $this->travel(61)->seconds();
        $this->withHeader('User-Agent', 'https://bad.example click here')->post('/reader/code', ['address' => 'ada@example.com']);
        $this->assertStringNotContainsString('bad.example', Mail::sent(ReaderCode::class)->last()->render(), 'nobody can write into the email');
    }

    private function order(string $email = 'ada@example.com'): ShopOrder
    {
        $order = ShopOrder::query()->create(['uuid' => (string) Str::uuid(), 'email' => $email, 'email_hash' => $this->hash($email), 'status' => ShopOrder::PAID, 'currency' => 'NGN', 'items_minor' => 850000, 'amount_minor' => 850000, 'delivery_minor' => 0, 'provider' => 'paystack', 'provider_reference' => Str::random(12)]);
        $order->forceFill(['paid_at' => now()->subDays(4)])->save();
        $order->items()->create(['name' => 'Mirror shirt', 'option' => 'M', 'quantity' => 1, 'unit_minor' => 850000]);

        return $order;
    }

    public function test_what_is_new_stands_first_and_only_for_its_buyer(): void
    {
        $order = $this->order();
        $order->shipments()->create(['number' => 1, 'status' => Shipment::DELIVERED, 'carrier' => 'other', 'carrier_name' => 'Example', 'sent_at' => now()->subDays(3), 'delivered_at' => now()->subDay()]);
        $try = PaymentAttempt::query()->create(['order_id' => $order->id, 'number' => 1, 'provider' => 'paystack', 'reference' => 'nms-1', 'state' => PaymentAttempt::PAID, 'amount_minor' => 850000, 'currency' => 'NGN']);
        ShopRefund::query()->create(['attempt_id' => $try->id, 'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'amount_minor' => 100000, 'currency' => 'NGN', 'reason' => 'x', 'state' => ShopRefund::ASKED]);
        $session = $this->signInOn(self::EDGE);
        $this->as($session)->get('/reader')->assertSeeInOrder(['account-nav', '#news', '#orders', 'What is new', 'Your parcel was delivered.', 'Your parcel was sent.', 'We got your payment.', 'What you bought'])->assertDontSee('We sent money back');
        ShopRefund::query()->update(['state' => ShopRefund::DONE, 'done_at' => now()]);
        $this->as($session)->get('/reader')->assertSee('We sent money back to you: ₦1,000.');
        $this->travel(61)->days();
        $this->as($this->signInOn(self::EDGE, 'eve@example.com'))->get('/reader')->assertDontSee('What is new')->assertDontSee('My returns');
        $this->as($this->signInOn(self::EDGE))->get('/reader')->assertDontSee('What is new');
    }

    public function test_returns_and_own_designs_are_in_the_account(): void
    {
        $order = $this->order();
        ShopReturn::query()->create(['uuid' => $uuid = ShopReturn::newUuid(), 'form' => ShopReturn::newUuid(), 'number' => 'R-1', 'order_id' => $order->id, 'kind' => ShopReturn::RETURN, 'reason' => 'size', 'wish' => 'size', 'status' => ShopReturn::ASKED, 'days' => 14, 'in_time' => true]);
        $shirt = Product::query()->create(['name' => 'Plain shirt', 'slug' => 'plain-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5], 'published' => true]);
        foreach (['r'.$this->hash() => 'For my brother', 'r'.$this->hash('eve@example.com') => 'Not yours'] as $owner => $name) {
            Design::query()->create(['uuid' => (string) Str::uuid(), 'owner' => $owner, 'product_id' => $shirt->id, 'name' => $name, 'content' => ['sides' => []], 'revision' => 1]);
        }
        $this->as($this->signInOn(self::EDGE))->get('/reader')->assertOk()->assertSee('My returns')->assertSee(route('shop.return.show', [$order->uuid, $uuid]), false)->assertSee('We got your request.')
            ->assertSee('My designs')->assertSee('For my brother')->assertDontSee('Not yours');
    }

    public function test_an_address_can_be_changed_by_its_owner_only(): void
    {
        $new = ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '9 New Road', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800 000 0000'];
        $ada = $this->signInOn(self::EDGE);
        $this->as($ada)->post('/reader/addresses', ['street' => '1 Old Road'] + $new);
        $address = CustomerAddress::query()->firstOrFail();
        $this->as($this->signInOn(self::EDGE, 'eve@example.com'))->put('/reader/addresses/'.$address->id, $new)->assertNotFound();
        $this->as($ada)->put('/reader/addresses/'.$address->id, ['street' => ''] + $new)->assertSessionHasErrorsIn('account', 'street');
        $this->as($ada)->put('/reader/addresses/'.$address->id, $new)->assertSessionHasNoErrors();
        $this->assertSame('9 New Road', $address->refresh()->address['street']);
        $this->assertTrue($address->is_default);
        $this->assertStringNotContainsString('New Road', (string) DB::table('customer_addresses')->value('address'));
        $this->as($ada)->get('/reader')->assertSee('9 New Road')->assertDontSee('1 Old Road')->assertSee('data-address=', false);
        // A changed address follows the rules of its country, like a new one.
        $there = ['country' => 'DE', 'city' => 'Berlin'] + $new;
        $this->as($ada)->put('/reader/addresses/'.$address->id, $there)->assertSessionHasErrorsIn('account', 'postcode');
        $this->as($ada)->put('/reader/addresses/'.$address->id, ['postcode' => '10115'] + $there)->assertSessionHasNoErrors();
        $this->assertSame('DE', $address->refresh()->address['country']);
    }

    /** The parts this page has of its own, like ShopStoreGermanTest. */
    public function test_the_new_parts_are_there_in_german(): void
    {
        $order = $this->order();
        $order->shipments()->create(['number' => 1, 'status' => Shipment::DELIVERED, 'carrier' => 'other', 'carrier_name' => 'Example', 'sent_at' => now()->subDays(3), 'delivered_at' => now()->subDay()]);
        $order->shipments()->create(['number' => 2, 'status' => Shipment::SENT, 'carrier' => 'other', 'carrier_name' => 'Example', 'sent_at' => now()]);
        $try = PaymentAttempt::query()->create(['order_id' => $order->id, 'number' => 1, 'provider' => 'paystack', 'reference' => 'nms-1', 'state' => PaymentAttempt::PAID, 'amount_minor' => 850000, 'currency' => 'NGN']);
        ShopRefund::query()->create(['attempt_id' => $try->id, 'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'amount_minor' => 100000, 'currency' => 'NGN', 'reason' => 'x', 'state' => ShopRefund::DONE, 'done_at' => now()]);
        ShopReturn::query()->create(['uuid' => ShopReturn::newUuid(), 'form' => ShopReturn::newUuid(), 'number' => 'R-1', 'order_id' => $order->id, 'kind' => ShopReturn::RETURN, 'reason' => 'size', 'wish' => 'size', 'status' => ShopReturn::ASKED, 'days' => 14, 'in_time' => true]);
        Design::query()->create(['uuid' => (string) Str::uuid(), 'owner' => 'r'.$this->hash(), 'name' => 'Example', 'content' => ['sides' => []], 'revision' => 1]);
        $this->signInOn(self::EDGE);
        $phone = $this->signInOn(self::PHONE);
        $this->as($phone)->post('/reader/addresses', ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Old Road', 'city' => 'Enugu', 'phone' => '+234 800 000 0000']);
        $missing = [];
        foreach ($this->sentences((string) $this->get('/reader')->assertOk()->assertSee('data-phrases="de"', false)->getContent(), '//main') as $sentence) {
            if (preg_match('/[a-z]{3}/i', str_replace(['Ada Obi', '1 Old Road', 'Enugu', 'Example', 'Mirror shirt', 'Safari on iPhone / iPad', 'Edge on Windows'], '', $sentence)) === 1 && $this->phrase('de', $sentence) === null) {
                $missing[] = $sentence;
            }
        }
        if (($list = getenv('PHRASES_TO')) !== false) {
            file_put_contents($list, json_encode($missing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $this->assertSame([], $missing, 'not in public/assets/phrases/de.json');
    }
}
