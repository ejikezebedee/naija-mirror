<?php

namespace Tests\Feature;

use App\Models\CustomerAddress;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\ShopCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Commerce milestone 03: what a buyer can do in "My account". Readers and buyers share one sign-in. */
class CustomerAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.delivery', ['home' => ['NGN' => 200000], 'abroad' => ['NGN' => 2500000]]);
    }

    private function hash(string $email = 'ada@example.com'): string
    {
        return app(CommentGuard::class)->emailHash($email);
    }

    private function reader(string $email = 'ada@example.com'): static
    {
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $this->hash($email), 'display_name' => 'Ada', 'created_at' => now()]);

        return $this->withSession(['reader_hash' => $this->hash($email), 'reader_name' => 'Ada', 'reader_epoch' => (int) DB::table('reader_profiles')->where('email_hash', $this->hash($email))->value('epoch')]);
    }

    private function address(array $with = []): array
    {
        return $with + ['name' => 'Ada Obi', 'country' => 'NG', 'street' => '1 Example Street', 'city' => 'Enugu', 'region' => '', 'postcode' => '', 'phone' => '+234 800 000 0000'];
    }

    private function shirt(array $with = []): Product
    {
        return Product::query()->create($with + ['name' => 'Mirror shirt', 'slug' => 'mirror-shirt', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 5], 'published' => true]);
    }

    private function bought(Product $shirt): ShopOrder
    {
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 2]);
        $this->post('/cart/checkout', $this->address(['currency' => 'NGN', 'email' => 'ada@example.com']))->assertSessionHasNoErrors();
        $order = ShopOrder::query()->latest('id')->firstOrFail();
        app(ShopCheckout::class)->markPaid($order, 'test');

        return $order->refresh();
    }

    public function test_addresses_are_kept_encrypted_and_only_for_their_owner(): void
    {
        $this->post('/reader/addresses', $this->address())->assertRedirect(route('reader'));
        $this->assertSame(0, CustomerAddress::query()->count(), 'nothing without signing in');
        $this->reader()->post('/reader/addresses', $this->address())->assertSessionHasNoErrors();
        $this->reader()->post('/reader/addresses', $this->address(['street' => '2 Second Street', 'default' => '1']));
        $this->assertStringNotContainsString('Example Street', (string) DB::table('customer_addresses')->value('address'));
        [$first, $second] = CustomerAddress::query()->orderBy('id')->get()->all();
        $this->assertFalse($first->is_default);
        $this->assertTrue($second->is_default);
        $this->reader()->get('/reader')->assertOk()->assertSee('1 Example Street')->assertSee('2 Second Street');

        $this->reader('eve@example.com')->get('/reader')->assertDontSee('Example Street');
        $this->reader('eve@example.com')->delete('/reader/addresses/'.$first->id)->assertNotFound();
        $this->reader('eve@example.com')->put('/reader/addresses/'.$first->id.'/default')->assertNotFound();
        $this->reader()->delete('/reader/addresses/'.$second->id);
        $this->assertTrue($first->refresh()->is_default, 'one address is always the usual one');
    }

    public function test_an_account_holds_five_addresses(): void
    {
        foreach (range(1, 5) as $n) {
            $this->reader()->post('/reader/addresses', $this->address(['street' => "$n Street"]))->assertSessionHasNoErrors();
        }
        $this->reader()->post('/reader/addresses', $this->address(['street' => '6 Street']))->assertSessionHasErrorsIn('account', 'street');
        $this->reader()->post('/reader/addresses', $this->address(['country' => 'XX']))->assertSessionHasErrorsIn('account', 'country');
        $this->assertSame(5, CustomerAddress::query()->count());
    }

    public function test_the_checkout_is_filled_in_with_the_usual_address(): void
    {
        $shirt = $this->shirt();
        $this->reader()->post('/reader/addresses', $this->address());
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M']);
        $this->get('/cart')->assertOk()->assertSee('value="1 Example Street"', false)->assertSee('value="Enugu"', false);
        $this->post('/reader/logout');
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M']);
        $this->get('/cart')->assertDontSee('1 Example Street');
    }

    public function test_an_address_is_kept_at_checkout_only_when_asked(): void
    {
        $shirt = $this->shirt();
        $this->reader()->post('/cart', ['product' => $shirt->id, 'option' => 'M']);
        $this->get('/cart')->assertSee('Keep this address in my account');
        $this->post('/cart/checkout', $this->address(['currency' => 'NGN', 'email' => 'ada@example.com']))->assertSessionHasNoErrors();
        $this->assertSame(0, CustomerAddress::query()->count());
        $this->post('/cart/checkout', $this->address(['currency' => 'NGN', 'email' => 'ada@example.com', 'keep_address' => '1']));
        $this->post('/cart/checkout', $this->address(['currency' => 'NGN', 'email' => 'ada@example.com', 'keep_address' => '1']));
        $this->assertSame(1, CustomerAddress::query()->count(), 'the same address is kept once');
    }

    public function test_the_name_can_be_changed(): void
    {
        $this->reader()->put('/reader/name', ['display_name' => ' Ada Obi '])->assertSessionHasNoErrors()->assertSessionHas('reader_name', 'Ada Obi');
        $this->assertSame('Ada Obi', DB::table('reader_profiles')->value('display_name'));
        $this->reader()->put('/reader/name', ['display_name' => "a\u{0}b"])->assertSessionHasErrorsIn('account', 'display_name');
    }

    public function test_signing_out_everywhere_ends_other_browsers_and_keeps_this_one(): void
    {
        $this->reader()->post('/reader/everywhere')->assertRedirect(route('reader'))->assertSessionHas('reader_hash');
        $this->get('/reader')->assertSee('My account');
        $this->withSession(['reader_hash' => $this->hash(), 'reader_epoch' => 0])->get('/reader')->assertSee('Email me a code')->assertDontSee('My account');
        // Someone who signed in before this version has no number in the session: it counts as the first one.
        $this->flushSession()->withSession(['reader_hash' => $this->hash()])->get('/reader')->assertSee('Email me a code');
    }

    public function test_buying_again_fills_the_cart_with_what_is_still_sold(): void
    {
        $shirt = $this->shirt();
        $order = $this->bought($shirt);
        $this->reader()->get('/reader')->assertSee('Buy again')->assertSee('To send');
        $this->reader()->post('/reader/orders/'.$order->uuid.'/again')->assertRedirect(route('shop.cart'));
        $this->get('/cart')->assertSee('Mirror shirt')->assertSee('value="2"', false);
        $this->reader('eve@example.com')->post('/reader/orders/'.$order->uuid.'/again')->assertNotFound();
        $shirt->update(['published' => false]);
        $this->flushSession();
        $this->reader()->post('/reader/orders/'.$order->uuid.'/again')->assertRedirect(route('reader'))->assertSessionHas('account');
    }

    public function test_a_refund_is_shown_in_the_account(): void
    {
        $order = $this->bought($this->shirt());
        app(ShopCheckout::class)->markRefunded($order, null);
        $this->reader()->get('/reader')->assertSee('Refunded on '.now()->format('j F Y'));
    }

    public function test_the_buyer_gets_a_copy_of_everything_about_them(): void
    {
        $order = $this->bought($this->shirt());
        $this->reader()->post('/reader/addresses', $this->address());
        $this->get('/reader/data')->assertOk();
        $data = $this->reader()->get('/reader/data')->assertHeader('Cache-Control', 'no-store, private')->assertDownload('naija-mirror-my-data.json')->json();
        $this->assertSame('Ada', $data['profile']['display_name']);
        $this->assertSame('1 Example Street', $data['addresses'][0]['street']);
        $this->assertSame([$order->number(), 'ada@example.com', 'Mirror shirt'], [$data['orders'][0]['number'], $data['orders'][0]['email'], $data['orders'][0]['items'][0]['name']]);
        $this->assertStringNotContainsString($this->hash(), (string) json_encode($data));
        $eve = $this->flushSession()->reader('eve@example.com')->get('/reader/data')->json();
        $this->assertSame([], $eve['orders']);
        $this->flushSession()->get('/reader/data')->assertRedirect(route('reader'));
    }

    public function test_deleting_the_account_removes_it_and_keeps_the_payment_record(): void
    {
        $order = $this->bought($this->shirt());
        $this->reader()->post('/reader/addresses', $this->address());
        $this->reader()->delete('/reader')->assertSessionHasErrorsIn('account', 'sure');
        $this->reader()->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'))->assertSessionMissing('reader_hash');
        $this->assertSame([0, 0], [DB::table('reader_profiles')->count(), CustomerAddress::query()->count()]);
        $this->assertTrue($order->refresh()->isPaid());
        $this->withSession(['reader_hash' => $this->hash(), 'reader_epoch' => 0])->get('/reader')->assertSee('Email me a code');
    }

    public function test_a_buyer_account_opens_nothing_in_the_newsroom(): void
    {
        $this->reader()->get(route('admin.shop.orders'))->assertRedirect(route('login'));
    }

    public function test_a_corrected_address_is_not_taken_for_the_old_one(): void
    {
        $this->reader()->post('/reader/addresses', $this->address(['postcode' => '1234']));
        $this->reader()->post('/reader/addresses', $this->address(['postcode' => '01234', 'default' => '1']));
        $this->assertSame(['01234', '1234'], CustomerAddress::query()->orderByDesc('is_default')->get()->map(fn ($a) => $a->address['postcode'])->all());
    }

    public function test_every_session_of_a_deleted_account_ends_and_a_new_account_does_not_bring_it_back(): void
    {
        // Signed in before accounts had a number, then the account was deleted elsewhere.
        $this->withSession(['reader_hash' => $this->hash()])->get('/reader')->assertDontSee('My account');
        $this->withSession(['reader_hash' => $this->hash()])->post('/reader/addresses', $this->address());
        $this->assertSame(0, CustomerAddress::query()->count());
        $this->assertFalse(app(\App\Services\Shop\Customers::class)->keep($this->hash(), $this->address()));
        \App\Services\Shop\Customers::signIn($this->app['session.store'], $this->hash());
        $this->withSession(['reader_hash' => $this->hash(), 'reader_epoch' => 0])->get('/reader')->assertDontSee('My account');
    }

    public function test_an_old_gift_link_does_not_open_an_existing_account(): void
    {
        $this->reader()->post('/reader/addresses', $this->address());
        $this->flushSession();
        $service = app(\App\Services\Membership\MembershipService::class);
        $order = \App\Models\MembershipOrder::query()->forceCreate(['uuid' => (string) \Str::uuid(), 'kind' => 'gift', 'plan' => 'month', 'amount_minor' => 100, 'currency' => 'NGN', 'email_hash' => $this->hash('obi@example.com'), 'email' => 'obi@example.com', 'gift' => ['to' => ['ada@example.com'], 'from' => 'Obi', 'note' => null], 'provider' => 'paystack', 'status' => 'pending']);
        $link = array_values($service->markPaid($order, 'ref'))[0];
        $this->post(parse_url($link, PHP_URL_PATH))->assertRedirect(route('reader'))->assertSessionMissing('reader_hash');
        $this->get('/reader')->assertSee('has started')->assertSee('Email me a code');
        $this->assertSame(1, \App\Models\Membership::query()->where('email_hash', $this->hash())->count());
    }

    public function test_the_buyer_is_told_when_an_address_could_not_be_kept(): void
    {
        foreach (range(1, 5) as $n) {
            $this->reader()->post('/reader/addresses', $this->address(['street' => "$n Street"]));
        }
        $this->reader()->post('/cart', ['product' => $this->shirt()->id, 'option' => 'M']);
        $to = $this->post('/cart/checkout', $this->address(['currency' => 'NGN', 'email' => 'ada@example.com', 'street' => '6 Street', 'keep_address' => '1']))->headers->get('Location');
        $this->get($to)->assertOk()->assertSee('this one was not kept');
    }

    public function test_buying_again_adds_to_the_cart_and_says_what_is_missing(): void
    {
        $shirt = $this->shirt();
        $order = $this->bought($shirt);
        $order->items()->create(['name' => 'Old poster', 'quantity' => 1, 'unit_minor' => 100]);
        $this->flushSession();
        $this->reader()->post('/cart', ['product' => $shirt->id, 'option' => 'M', 'quantity' => 3]);
        $this->post('/reader/orders/'.$order->uuid.'/again');
        $this->get('/cart')->assertSee('value="3"', false)->assertSee('Not on sale now: Old poster');
    }

    public function test_the_copy_does_not_tell_that_a_comment_was_held(): void
    {
        $article = $this->published($this->staff(\App\Enums\Role::Editor));
        foreach (['approved', 'pending'] as $status) {
            \App\Models\Comment::query()->forceCreate(['article_id' => $article->id, 'display_name' => 'Ada', 'body' => "A $status comment", 'status' => $status, 'email_hash' => $this->hash()]);
        }
        $this->assertSame(['A approved comment'], array_column($this->reader()->get('/reader/data')->json('public_comments'), 'text'));
    }

    public function test_an_account_with_a_running_renewal_is_not_deleted(): void
    {
        \App\Models\Membership::query()->create(['email_hash' => $this->hash(), 'email' => 'ada@example.com', 'plan' => 'month', 'source' => 'payment', 'renews' => true, 'started_at' => now(), 'ends_at' => now()->addMonth()]);
        $this->reader()->delete('/reader', ['sure' => '1'])->assertSessionHasErrorsIn('account', 'sure');
        $this->assertSame(1, DB::table('reader_profiles')->count());
    }

    public function test_everything_works_before_the_new_tables_are_there(): void
    {
        $shirt = $this->shirt();
        $this->bought($shirt);
        $story = $this->published($this->staff(\App\Enums\Role::Editor));
        $owner = $this->staff(\App\Enums\Role::Owner);
        (require database_path('migrations/2026_12_24_000400_create_customer_accounts.php'))->down();
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->withSession(['reader_hash' => $this->hash()]);
        $this->get('/reader')->assertOk()->assertSee('What you bought')->assertDontSee('My addresses')->assertDontSee('Buy again');
        $this->get('/')->assertOk();
        $this->get(route('article', $story->slug))->assertOk();
        $this->post('/cart', ['product' => $shirt->id, 'option' => 'M']);
        $this->get('/cart')->assertOk()->assertDontSee('Keep this address');
        $this->post('/cart/checkout', $this->address(['currency' => 'NGN', 'email' => 'ada@example.com']))->assertSessionHasNoErrors();
        $this->get('/reader/data')->assertNotFound();
        $this->get('/privacy')->assertOk()->assertDontSee('up to five addresses');
        $this->signIn($owner)->get('/admin/staff')->assertOk()->assertDontSee('Give one more right');
        $this->signIn($owner)->get('/admin/shop/orders')->assertOk();
    }
}
